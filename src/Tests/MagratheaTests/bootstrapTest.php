<?php

use Magrathea\Admin\AdminCsrf;
use Magrathea\Admin\DumpManager;
use Magrathea\Admin\Features\User\AdminUser;
use Magrathea\Admin\Features\User\AdminUserControl;
use Magrathea\Admin\Install;
use Magrathea\Bootstrap\SetupToken;
use Magrathea\Bootstrap\Start;
use Magrathea\Bootstrap\Steps;
use Magrathea\Config;
use Magrathea\DB\Database;
use Magrathea\Exceptions\MagratheaDBException;
use Magrathea\Exceptions\MagratheaException;
use Magrathea\MagratheaPHP;
use Magrathea\ProjectCheck;
use Magrathea\Tests\TestsHelper;

// Database that never connects: OpenConnectionPlease() fails with $connectError; the table lookup answers with $tables,
// the columns' with $columns (table => rows; $columnsError throws instead)
class SetupFakeDatabase extends Database {
	public $log = [];
	public $connectError = null;
	public $tables = [];
	public $columns = [];
	public $columnsError = null;
	public function Reset(): static {
		$this->SetConnectionArray(null);
		$this->log = [];
		$this->connectError = null;
		$this->tables = [];
		$this->columns = [];
		$this->columnsError = null;
		return $this;
	}
	public function OpenConnectionPlease(): bool {
		$this->log[] = "connect";
		if($this->connectError) throw new MagratheaDBException($this->connectError);
		return true;
	}
	public function Escape($value): string {
		return addslashes((string)$value);
	}
	public function QueryAll(string $sql) {
		$this->log[] = $sql;
		if(str_contains($sql, "FROM information_schema.TABLES")) {
			return array_map(fn($t) => ["name" => $t, "type" => "BASE TABLE", "engine" => "InnoDB", "rows" => "3", "collation" => "", "comment" => ""], $this->tables);
		}
		if(str_contains($sql, "FROM information_schema.COLUMNS")) {
			if($this->columnsError) throw new MagratheaDBException($this->columnsError);
			foreach($this->columns as $table => $rows) {
				if(str_contains($sql, "TABLE_NAME = '".addslashes($table)."'")) return $rows;
			}
		}
		return [];
	}
	public function QueryRow(string $sql): array|object {
		$this->log[] = $sql;
		if(str_starts_with($sql, "SELECT TABLE_NAME AS `name` FROM information_schema.TABLES")) {
			foreach($this->tables as $t) {
				if(str_ends_with($sql, "TABLE_NAME = '".$t."'")) return ["name" => $t];
			}
			return [];
		}
		return ["global_tz" => "SYSTEM", "session_tz" => "SYSTEM", "mysql_now" => date("Y-m-d H:i:s"), "mysql_offset" => date("Z")];
	}
}

// the admin's install, recorded
class SetupFakeInstall extends Install {
	public $calls = [];
	public $rows = [];
	public function InstallDatabase() {
		$this->calls[] = ["InstallDatabase"];
		return $this->rows;
	}
	public function CreateFirstUser($username, $password): AdminUser {
		$this->calls[] = ["CreateFirstUser", $username, $password];
		return new AdminUser();
	}
}

// the admin's Start with a controllable user count
class SetupFakeAdminStart extends \Magrathea\Admin\Start {
	public $users = 0;
	protected function Initialize() { return $this; }
	public function HasUsers(): bool { return $this->users > 0; }
}

// the admin's users: GetWhere() filters $users (static, as GetWhere() is); SetNewPassword() is recorded
class SetupFakeUserControl extends AdminUserControl {
	public static $users = [];
	public static $wheres = [];
	public $calls = [];
	public $saveResult = ["success" => true];
	public static function GetWhere(string|array $arr, $condition = "AND") {
		static::$wheres[] = $arr;
		return array_values(array_filter(static::$users, function($user) use ($arr) {
			foreach($arr as $field => $value) if($user->$field != $value) return false;
			return true;
		}));
	}
	public function SetNewPassword(AdminUser $user, string $pwd) {
		$this->calls[] = ["SetNewPassword", $user->email, $pwd];
		return $this->saveResult;
	}
	public static function User(int $id, string $email, int $role, bool $active = true, ?string $lastLogin = null): AdminUser {
		$user = new AdminUser();
		$user->id = $id;
		$user->email = $email;
		$user->role_id = $role;
		$user->active = $active ? 1 : 0;
		$user->last_login = $lastLogin;
		return $user;
	}
}

// dumps, recorded
class SetupFakeDumpManager extends DumpManager {
	public $calls = [];
	public $importResult = null;
	public function __construct() { }
	public function Files(): array { return [["name" => "a.sql", "size" => 10, "date" => 0, "usable" => true]]; }
	public function Import($file, $confirm = null, $driver = null, bool $continue = false): array {
		$this->calls[] = ["Import", $file, $confirm, $driver, $continue];
		return $this->importResult;
	}
	public function WritableFolder(): ?string { return "/backups"; }
	public function ImportUpload($upload, $confirm = null, $driver = null, bool $continue = false): array {
		$this->calls[] = ["ImportUpload", $upload, $confirm, $driver, $continue];
		return $this->importResult;
	}
	public function ImportSql($sql, $confirm = null, $driver = null, bool $continue = false): array {
		$this->calls[] = ["ImportSql", $sql, $confirm, $driver, $continue];
		return $this->importResult;
	}
}

class bootstrapTest extends \PHPUnit\Framework\TestCase {

	private $root;
	private $previousConfigPath;
	private $previousMagRoot;
	private $previousAppRoot;
	private $previousZone;
	private $previousDb;
	private SetupFakeDatabase $db;
	private SetupFakeInstall $install;
	private SetupFakeAdminStart $admin;
	private SetupFakeDumpManager $dumps;
	private SetupFakeUserControl $users;

	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir()."/magrathea-setup-".getmypid();
		system('rm -rf -- '.escapeshellarg($this->root));
		mkdir($this->root."/app", 0777, true);
		$this->previousConfigPath = Config::Instance()->GetPath();
		$this->previousMagRoot = MagratheaPHP::Instance()->magRoot;
		$this->previousAppRoot = MagratheaPHP::Instance()->appRoot;
		$this->previousZone = date_default_timezone_get();
		$this->previousDb = Database::Instance();
		$this->db = SetupFakeDatabase::Instance()->Reset();
		Database::MockClass($this->db);
		$_SESSION = [];
		$_SERVER["REQUEST_URI"] = "/setup.php?step=x";

		$this->install = new SetupFakeInstall();
		$this->admin = SetupFakeAdminStart::Instance();
		$this->admin->users = 0;
		$this->dumps = new SetupFakeDumpManager();
		$this->users = new SetupFakeUserControl();
		SetupFakeUserControl::$users = [];
		SetupFakeUserControl::$wheres = [];
		$start = Start::Instance()->SetMagRoot($this->root);
		$start->SetSteps(new Steps($start, $this->dumps, $this->install, $this->admin, $this->users));
	}

	protected function tearDown(): void {
		Start::Instance()->SetSteps(null);
		Database::MockClass($this->previousDb);
		Config::Instance()->SetConfig(null)->SetEnvironment(null)->SetPath($this->previousConfigPath)->SetConfigFile("magrathea.conf");
		MagratheaPHP::Instance()->magRoot = $this->previousMagRoot;
		MagratheaPHP::Instance()->appRoot = $this->previousAppRoot;
		date_default_timezone_set($this->previousZone);
		$_SESSION = [];
		@chmod($this->root."/configs", 0777);
		system('rm -rf -- '.escapeshellarg($this->root));
		parent::tearDown();
	}

	private function Start(): Start {
		return Start::Instance();
	}
	private function Token(): SetupToken {
		return $this->Start()->Token();
	}
	private function Csrf(): string {
		return AdminCsrf::Instance()->GetToken();
	}

	// writes configs/magrathea.conf; the wizard reads it from disk
	private function WriteConfig(array $sections, string $environment = "dev"): void {
		@mkdir($this->root."/configs", 0777, true);
		$ini = "[general]\n\tuse_environment = \"".$environment."\"\n";
		foreach($sections as $section => $values) {
			$ini .= "[".$section."]\n";
			foreach($values as $key => $value) $ini .= "\t".$key." = ".(is_bool($value) ? ($value ? "true" : "false") : "\"".$value."\"")."\n";
		}
		file_put_contents($this->root."/configs/magrathea.conf", $ini);
		$this->Start()->ReloadConfig();
	}
	private function ReadConfig(): array {
		return parse_ini_file($this->root."/configs/magrathea.conf", true);
	}

	// a verified session: the token issued, typed, accepted
	private function VerifiedSession(): void {
		$this->Token()->Issue();
		$this->assertTrue($this->Start()->Verify($this->Token()->Token()));
		$this->assertTrue($this->Start()->IsVerified());
	}

	private function Post(array $post, array $get = []): array {
		return $this->Start()->Handle("POST", $get, $post + ["csrf" => $this->Csrf()]);
	}

	private function Render(array $page): string {
		ob_start();
		try {
			$this->Start()->Render($page);
		} finally {
			$html = ob_get_clean();
		}
		return $html;
	}

	private function ValidConfigForm(array $overrides = []): array {
		return array_merge([
			"action" => "save-config",
			"environment" => "dev",
			"db_host" => "localhost", "db_port" => "3306", "db_name" => "app_db", "db_user" => "app", "db_pass" => "s3cret!pass",
			"timezone" => "America/Sao_Paulo",
			"app_url" => "https://app.example.com",
			"logs_path" => $this->root."/logs", "cache_path" => $this->root."/cache", "backups_path" => $this->root."/backups",
			"jwt_key" => "abc123",
		], $overrides);
	}

	// THE LOCK (2.4.0's bootstrap_unlocked, still the maintenance mode's flag)

	private function MockConfig(array $dev, array $production = [], array $general = []) {
		Config::Instance()->SetConfig([
			"general" => array_merge(["use_environment" => "dev"], $general),
			"dev" => $dev,
			"production" => $production,
		])->SetEnvironment(null);
	}

	function testLockedWithFalsyValues() {
		TestsHelper::Print("testing the wizard's flag: missing and falsy values lock...");
		$this->MockConfig(["db_host" => "localhost"]);
		$this->assertFalse($this->Start()->IsUnlocked());
		// parse_ini_file turns a bare `false` into ""; quoted strings stay as written
		foreach(["", "0", "false", "off", "no", false, null] as $value) {
			$this->MockConfig(["bootstrap_unlocked" => $value]);
			$this->assertFalse($this->Start()->IsUnlocked(), "unlocked with ".var_export($value, true));
		}
	}

	function testOnlyTheActiveEnvironmentUnlocks() {
		TestsHelper::Print("testing the wizard's flag: only the active environment's counts...");
		$this->MockConfig([], ["bootstrap_unlocked" => "1"]);
		$this->assertFalse($this->Start()->IsUnlocked());
		$this->MockConfig([], [], ["bootstrap_unlocked" => "1"]);
		$this->assertFalse($this->Start()->IsUnlocked(), "[general]");
		$this->MockConfig(["bootstrap_unlocked" => "1"]);
		Config::Instance()->SetEnvironment("staging");
		$this->assertFalse($this->Start()->IsUnlocked(), "a missing environment");
		foreach(["1", "true", true] as $value) {
			$this->MockConfig(["bootstrap_unlocked" => $value]);
			$this->assertTrue($this->Start()->IsUnlocked(), "locked with ".var_export($value, true));
		}
	}

	function testSampleConfigUnlocksDevOnly() {
		TestsHelper::Print("testing sample config unlocks dev only...");
		$config = Config::Instance();
		$config->SetConfig(null)->SetEnvironment(null)
			->SetPath(__DIR__."/../../Bootstrap/docs")->SetConfigFile("magrathea.conf.sample");
		$this->assertSame("dev", $config->GetEnvironment());
		$this->assertTrue($this->Start()->IsUnlocked());
		$config->SetEnvironment("production");
		$this->assertFalse($this->Start()->IsUnlocked());
	}

	// ENTRY AND MODES

	function testAppPathSetsTheRootAndTheConfigPath() {
		TestsHelper::Print("testing Start::AppPath(): magRoot is the app's parent, Config reads <magRoot>/configs...");
		$this->Start()->AppPath($this->root."/app");
		$this->assertSame(realpath($this->root), MagratheaPHP::Instance()->magRoot);
		$this->assertSame(realpath($this->root)."/configs/magrathea.conf", $this->Start()->ConfigFilePath());
		$this->assertSame(realpath($this->root)."/configs", Config::Instance()->GetPath());
	}

	function testModes() {
		TestsHelper::Print("testing the wizard's modes: no config is setup, a config needs the flag...");
		$this->assertSame(Start::SETUP, $this->Start()->Mode());
		$this->WriteConfig(["dev" => ["db_host" => "x"]]);
		$this->assertSame(Start::LOCKED, $this->Start()->Mode());
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true]]);
		$this->assertSame(Start::MAINTENANCE, $this->Start()->Mode());
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true]], "production");
		$this->assertSame(Start::LOCKED, $this->Start()->Mode(), "the flag in another environment");
	}

	function testLockedAnswers403AndIssuesNoToken() {
		TestsHelper::Print("testing a locked wizard: 403, the locked page, no token...");
		$this->WriteConfig(["dev" => ["db_host" => "<b>x</b>"]]);
		$page = $this->Start()->Handle("GET");
		$this->assertSame(403, $page["status"]);
		$this->assertSame("locked", $page["view"]);
		$this->assertFileDoesNotExist($this->root."/configs/.setup-token");
		$html = $this->Render($page);
		$this->assertStringContainsString("The Setup Wizard is locked", $html);
		$this->assertStringContainsString("<b>dev</b>", $html);
		$this->assertStringNotContainsString("<b>x</b>", $html);
		$this->assertStringNotContainsString("<form", $html);
		// a locked wizard verifies nothing, even with the right token
		$this->assertFalse($this->Start()->Verify("0000-0000"));
	}

	function testSetupNeedsOnlyTheToken() {
		TestsHelper::Print("testing setup mode: no config, the token opens it...");
		$page = $this->Start()->Handle("GET");
		$this->assertSame(200, $page["status"]);
		$this->assertSame("token", $page["view"]);
		$this->assertSame(Start::SETUP, $page["mode"]);
		$this->assertFileExists($this->root."/configs/.setup-token");
		$html = $this->Render($page);
		$this->assertStringContainsString('name="token"', $html);
		$this->assertStringContainsString('name="csrf" value="'.$this->Csrf().'"', $html);
		$this->assertStringNotContainsString($this->root, $html, "no absolute path before the token");
		$this->assertStringNotContainsString($this->Token()->Token(), $html);

		$page = $this->Post(["action" => "verify", "token" => $this->Token()->Token()]);
		$this->assertSame(303, $page["status"]);
		$this->assertSame("/setup.php?step=requirements", $page["location"]);
		$this->assertTrue($this->Start()->IsVerified());
		$this->assertSame(hash("sha256", $this->Token()->Token()), $_SESSION[Start::SESSION_KEY]);
	}

	function testMaintenanceNeedsTheFlagAndTheToken() {
		TestsHelper::Print("testing maintenance mode: the flag and the token...");
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true]]);
		$page = $this->Start()->Handle("GET", ["step" => "requirements"]);
		$this->assertSame(403, $page["status"], "the flag alone isn't enough");
		$this->assertSame("token", $page["view"]);
		$this->VerifiedSession();
		$page = $this->Start()->Handle("GET", ["step" => "requirements"]);
		$this->assertSame(200, $page["status"]);
		$this->assertSame("step", $page["view"]);
		// removing the flag locks a verified session out
		$this->WriteConfig(["dev" => ["db_host" => "x"]]);
		$this->assertFalse($this->Start()->IsVerified());
		$this->assertSame(403, $this->Start()->Handle("GET", ["step" => "requirements"])["status"]);
	}

	// THE TOKEN

	function testTheTokenFile() {
		TestsHelper::Print("testing the token file: xxxx-xxxx, 0 failures, mode 0600, the folder 0750...");
		$this->assertTrue($this->Token()->Issue());
		$this->assertFalse($this->Token()->Issue(), "issued once");
		$file = $this->root."/configs/.setup-token";
		$this->assertMatchesRegularExpression('/^\d{4}-\d{4}\n0\n$/D', file_get_contents($file));
		$this->assertSame("0600", substr(sprintf("%o", fileperms($file)), -4));
		$this->assertSame("0750", substr(sprintf("%o", fileperms($this->root."/configs")), -4));
		$this->assertSame(0, $this->Token()->Failures());
	}

	function testUnwritableFolderExplainsWhatToCreate() {
		TestsHelper::Print("testing a configs folder the wizard can't write: a page that explains it...");
		if(function_exists("posix_geteuid") && posix_geteuid() === 0) $this->markTestSkipped("root writes anywhere");
		mkdir($this->root."/configs", 0555);
		$page = $this->Start()->Handle("GET");
		$this->assertSame(503, $page["status"]);
		$this->assertSame("no-folder", $page["view"]);
		$this->assertStringContainsString("mkdir -p", $this->Render($page));
	}

	function testNormalization() {
		TestsHelper::Print("testing the token's normalization: dashes and spaces are ignored...");
		foreach(["1234-5678", "12345678", " 1234 5678 ", "1234 - 5678", "12-34-56-78"] as $typed) {
			$this->assertSame("12345678", SetupToken::Normalize($typed), $typed);
		}
		foreach(["1234567", "123456789", "1234-567a", "", null, 12345678, ["12345678"], "１２３４５６７８", "1234\n5678"] as $typed) {
			$this->assertNull(SetupToken::Normalize($typed), var_export($typed, true));
		}
		$this->assertSame("0000-0042", SetupToken::Format("00000042"));
	}

	function testCheckComparesTheDigits() {
		TestsHelper::Print("testing SetupToken::Check(): both forms are accepted, a wrong one counts...");
		$this->Token()->Issue();
		$token = $this->Token()->Token();
		$digits = str_replace("-", "", $token);
		$this->assertTrue($this->Token()->Check($token));
		$this->assertTrue($this->Token()->Check($digits));
		$this->assertTrue($this->Token()->Check(substr($digits, 0, 4)." ".substr($digits, 4)));
		$this->assertSame(0, $this->Token()->Failures());
		$wrong = str_pad((string)(((int)$digits + 1) % 100000000), 8, "0", STR_PAD_LEFT);
		$this->assertFalse($this->Token()->Check($wrong));
		$this->assertFalse($this->Token()->Check("not a token"));
		$this->assertSame(2, $this->Token()->Failures());
		$this->assertSame($token, $this->Token()->Token(), "the token itself doesn't change");
	}

	function testTenFailuresLockAndDeletingTheLockIssuesANewToken() {
		TestsHelper::Print("testing 10 wrong tokens lock the wizard, and deleting the lock issues a new one...");
		$this->Start()->Handle("GET");
		$token = $this->Token()->Token();
		for($i = 1; $i < SetupToken::MAX_FAILURES; $i++) {
			$page = $this->Post(["action" => "verify", "token" => "wrong"]);
			$this->assertSame("token", $page["view"]);
			$this->assertStringContainsString((SetupToken::MAX_FAILURES - $i)." tries left", $page["error"]);
		}
		$page = $this->Post(["action" => "verify", "token" => "wrong"]);
		$this->assertSame(403, $page["status"]);
		$this->assertSame("locked-out", $page["view"]);
		$this->assertFileDoesNotExist($this->root."/configs/.setup-token");
		$this->assertFileExists($this->root."/configs/.setup-locked");

		// not even the right token, and nothing issued
		$this->assertSame("locked-out", $this->Post(["action" => "verify", "token" => $token])["view"]);
		$this->assertFalse($this->Start()->IsVerified());
		$this->assertSame("locked-out", $this->Start()->Handle("GET")["view"]);
		$this->assertFileDoesNotExist($this->root."/configs/.setup-token");
		$this->assertStringContainsString(".setup-locked", $this->Render($this->Start()->Handle("GET")));

		unlink($this->root."/configs/.setup-locked");
		$this->assertSame("token", $this->Start()->Handle("GET")["view"]);
		$this->assertFileExists($this->root."/configs/.setup-token");
		$this->assertSame(0, $this->Token()->Failures());
	}

	function testASpentTokenRejectsEvenTheRightOne() {
		TestsHelper::Print("testing a token at 10 failures (a request that waited for the lock) rejects the right one...");
		@mkdir($this->root."/configs", 0750);
		file_put_contents($this->root."/configs/.setup-token", "1234-5678\n".SetupToken::MAX_FAILURES."\n");
		$this->assertFalse($this->Token()->Check("1234-5678"));
	}

	function testATokenWithoutSessionIsntVerified() {
		TestsHelper::Print("testing a session is verified only with the token's hash...");
		$this->Token()->Issue();
		$this->assertFalse($this->Start()->IsVerified());
		$_SESSION[Start::SESSION_KEY] = "x";
		$this->assertFalse($this->Start()->IsVerified());
		$_SESSION[Start::SESSION_KEY] = $this->Token()->Token();
		$this->assertFalse($this->Start()->IsVerified(), "the token itself isn't its hash");
		$_SESSION[Start::SESSION_KEY] = ["array"];
		$this->assertFalse($this->Start()->IsVerified());
	}

	function testChangingTheTokenFileRevokesTheSession() {
		TestsHelper::Print("testing deleting or replacing the token file revokes the session...");
		$this->VerifiedSession();
		file_put_contents($this->root."/configs/.setup-token", "9999-9999\n0\n");
		if($this->Token()->Token() === "9999-9999") $this->assertFalse($this->Start()->IsVerified(), "replaced");
		$this->VerifiedSession();
		unlink($this->root."/configs/.setup-token");
		$this->assertFalse($this->Start()->IsVerified(), "deleted");
		// the next request issues a new token, which the old session doesn't have
		$page = $this->Start()->Handle("GET", ["step" => "requirements"]);
		$this->assertSame(403, $page["status"]);
		$this->assertSame("token", $page["view"]);
		$this->assertFalse($this->Start()->IsVerified());
	}

	// REQUESTS

	function testStepsAndActionsWithoutASessionGet403() {
		TestsHelper::Print("testing every step and action without a verified session: 403, nothing runs...");
		foreach(array_keys(Start::STEPS) as $step) {
			$page = $this->Start()->Handle("GET", ["step" => $step]);
			$this->assertSame(403, $page["status"], $step);
			$this->assertSame("token", $page["view"], $step);
		}
		foreach(array_keys(Start::ACTIONS) as $action) {
			$page = $this->Post(["action" => $action] + $this->ValidConfigForm(["action" => $action]));
			$this->assertSame(403, $page["status"], $action);
			$this->assertSame("token", $page["view"], $action);
		}
		$this->assertFileDoesNotExist($this->root."/configs/magrathea.conf");
		$this->assertSame([], $this->install->calls);
		$this->assertSame([], $this->dumps->calls);
		$this->assertFileExists($this->root."/configs/.setup-token", "finish didn't run");
	}

	function testPostsWithoutTheCsrfTokenAreRefused() {
		TestsHelper::Print("testing POSTs without the CSRF token are refused...");
		$this->Token()->Issue();
		$token = $this->Token()->Token();
		foreach([[], ["csrf" => ""], ["csrf" => "wrong"], ["csrf" => ["x"]]] as $csrf) {
			$page = $this->Start()->Handle("POST", [], ["action" => "verify", "token" => $token] + $csrf);
			$this->assertSame(403, $page["status"]);
			$this->assertStringContainsString("The form expired", $page["error"]);
		}
		$this->assertFalse($this->Start()->IsVerified(), "verify didn't run");
		$this->assertSame(0, $this->Token()->Failures(), "and counted nothing");

		$this->VerifiedSession();
		$page = $this->Start()->Handle("POST", [], $this->ValidConfigForm(["csrf" => "wrong"]));
		$this->assertSame(403, $page["status"]);
		$this->assertSame("step", $page["view"]);
		$this->assertFileDoesNotExist($this->root."/configs/magrathea.conf");
	}

	function testUnknownStepsAndActionsAre404() {
		TestsHelper::Print("testing unknown steps and actions: 404...");
		$this->VerifiedSession();
		foreach(["config-file", "../../Start", "tools", ["x"]] as $step) {
			$this->assertSame(404, $this->Start()->Handle("GET", ["step" => $step])["status"], var_export($step, true));
		}
		foreach(["run-query", "user-reset", "users-get", "show-tables", "install-admin-preview", "database-test", "../x", "", null] as $action) {
			$this->assertSame(404, $this->Post(["action" => $action])["status"], var_export($action, true));
		}
		$this->assertSame(200, $this->Start()->Handle("GET")["status"], "no step: the first one");
	}

	function testStepOrder() {
		TestsHelper::Print("testing the steps' order...");
		$this->assertSame(["requirements", "configuration", "structure", "database", "import", "admin", "tables", "checks", "finish"], array_keys(Start::STEPS));
		$this->assertSame("Database", Start::STEPS["database"]);
		$this->assertSame("Tables", Start::STEPS["tables"]);
		foreach(Start::ACTIONS as $action => $step) {
			$this->assertArrayHasKey($step, Start::STEPS, $action);
		}
	}

	function testEveryHandlerRefusesWithoutASession() {
		TestsHelper::Print("testing every Steps handler refuses a session that isn't verified...");
		$steps = $this->Start()->Steps();
		$this->Token()->Issue();
		$calls = [
			"View" => fn() => $steps->View("requirements"),
			"Run" => fn() => $steps->Run("save-config", $this->ValidConfigForm()),
			"Requirements" => fn() => $steps->Requirements(),
			"ConfigurationForm" => fn() => $steps->ConfigurationForm(),
			"SaveConfiguration" => fn() => $steps->SaveConfiguration($this->ValidConfigForm()),
			"Structure" => fn() => $steps->Structure(),
			"Database" => fn() => $steps->Database(),
			"ConnectDatabase" => fn() => $steps->ConnectDatabase(),
			"Dumps" => fn() => $steps->Dumps(),
			"Upload" => fn() => $steps->Upload(["name" => "a.sql"]),
			"Paste" => fn() => $steps->Paste("SELECT 1;"),
			"Import" => fn() => $steps->Import("a.sql", "app_db"),
			"Admin" => fn() => $steps->Admin(),
			"InstallAdmin" => fn() => $steps->InstallAdmin(),
			"GeneratePassword" => fn() => $steps->GeneratePassword("a@b.com"),
			"CreateAdmin" => fn() => $steps->CreateAdmin("a@b.com", "123456789012"),
			"SuperAdmins" => fn() => $steps->SuperAdmins(),
			"ResetPassword" => fn() => $steps->ResetPassword(1, "123456789012"),
			"Tables" => fn() => $steps->Tables(),
			"Checks" => fn() => $steps->Checks(),
			"FinishForm" => fn() => $steps->FinishForm(),
			"Finish" => fn() => $steps->Finish(),
		];
		// every public handler is listed
		$public = array_map(fn($m) => $m->getName(), (new \ReflectionClass(Steps::class))->getMethods(\ReflectionMethod::IS_PUBLIC));
		$this->assertEqualsCanonicalizing(array_merge(array_keys($calls), ["__construct", "Start", "Defaults"]), $public);
		foreach($calls as $name => $call) {
			try {
				$call();
				$this->fail($name." ran without a verified session");
			} catch(MagratheaException $ex) {
				$this->assertSame(403, $ex->getCode(), $name);
			}
		}
		$this->assertFileDoesNotExist($this->root."/configs/magrathea.conf");
		$this->assertSame([], $this->install->calls);
		$this->assertSame([], $this->dumps->calls);
		$this->assertFileExists($this->root."/configs/.setup-token");
	}

	function testEveryStepRenders() {
		TestsHelper::Print("testing every step renders, without and with a config...");
		$this->VerifiedSession();
		foreach(array_keys(Start::STEPS) as $step) {
			$page = $this->Start()->Handle("GET", ["step" => $step]);
			$this->assertSame(200, $page["status"], $step);
			$this->assertNull($page["error"], $step.": ".$page["error"]);
			$html = $this->Render($page);
			$this->assertStringContainsString("<h2>".Start::STEPS[$step], $html, $step);
			$this->assertStringNotContainsString("cdn.", $html, "no external assets");
			$this->assertStringNotContainsString("<script", $html, "no JavaScript");
			$this->assertDoesNotMatchRegularExpression('/level-[A-Z]/', $html, "levels are lowercase, as the CSS");
		}
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true, "db_host" => "h", "db_name" => "app_db", "db_user" => "u",
			"backups_path" => $this->root, "timezone" => "America/Sao_Paulo"]]);
		$this->db->tables = ["<i>articles</i>", ProjectCheck::ADMIN_TABLE];
		foreach(array_keys(Start::STEPS) as $step) {
			$page = $this->Start()->Handle("GET", ["step" => $step]);
			$this->assertSame(200, $page["status"], $step);
			$html = $this->Render($page);
			$this->assertStringContainsString("<h2>".Start::STEPS[$step], $html, $step);
			$this->assertStringNotContainsString("<i>articles</i>", $html, $step.": escaped");
		}
	}

	function testNoConfigInLogModeDoesntDie() {
		TestsHelper::Print("testing every step without a config, Debugger LOG: a config exception is shown, not fatal...");
		// in LOG mode a killer MagratheaConfigException calls ErrorManager::DisplayException() from its constructor
		$previous = \Magrathea\Debugger::Instance()->GetType();
		\Magrathea\Debugger::Instance()->SetType(\Magrathea\Debugger::LOG);
		try {
			$this->VerifiedSession();
			foreach(array_keys(Start::STEPS) as $step) {
				$page = $this->Start()->Handle("GET", ["step" => $step]);
				$this->assertSame(200, $page["status"], $step);
				$this->Render($page);
			}
			$findings = array_merge(...array_column($this->Start()->Handle("GET", ["step" => "checks"])["data"]["sections"], "findings"));
			$this->assertStringContainsString("No config file", implode("\n", array_column($findings, "message")));
			$this->assertFalse(\Magrathea\Errors\ErrorManager::Instance()->ThrowErrors(false), "restored");
		} finally {
			\Magrathea\Debugger::Instance()->SetType($previous);
		}
	}

	// 1. REQUIREMENTS

	function testRequirementsNeedNoConfig() {
		TestsHelper::Print("testing the Requirements step: findings without a config...");
		$this->VerifiedSession();
		$findings = $this->Start()->Steps()->Requirements()["findings"];
		$messages = implode("\n", array_column($findings, "message"));
		$this->assertStringContainsString("PHP ".PHP_VERSION, $messages);
		$this->assertStringContainsString("The configs folder `".$this->root."/configs` exists and is writable", $messages);
	}

	// 2. CONFIGURATION

	function testSetupWritesTheConfig() {
		TestsHelper::Print("testing the Configuration step writes magrathea.conf in setup mode...");
		$this->VerifiedSession();
		$form = $this->Start()->Steps()->ConfigurationForm();
		$this->assertTrue($form["environmentEditable"]);
		$this->assertSame($this->root."/logs", $form["values"]["logs_path"]);
		$this->assertSame($this->root."/backups", $form["values"]["backups_path"]);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $form["values"]["jwt_key"]);
		$this->assertContains("Europe/Lisbon", $form["timezones"]);

		$page = $this->Post($this->ValidConfigForm(["environment" => "production", "db_pass" => "p\$ss;#=word"]));
		$this->assertSame(200, $page["status"]);
		$this->assertTrue($page["result"]["saved"], json_encode($page["result"]["errors"]));
		$config = $this->ReadConfig();
		$this->assertSame(["use_environment" => "production"], $config["general"]);
		$this->assertSame("p\$ss;#=word", $config["production"]["db_pass"]);
		$this->assertSame("America/Sao_Paulo", $config["production"]["timezone"]);
		$this->assertSame("3306", $config["production"]["db_port"]);
		$this->assertSame("1", $config["production"]["bootstrap_unlocked"], "so the next steps open");
		// now maintenance mode, and still verified
		$this->assertSame(Start::MAINTENANCE, $page["mode"]);
		$this->assertTrue($this->Start()->IsVerified());
		$this->assertSame("production", Config::Instance()->GetEnvironment());
	}

	function testMaintenanceEditsOnlyTheActiveSection() {
		TestsHelper::Print("testing the Configuration step edits only the active section in maintenance mode...");
		$this->WriteConfig([
			"dev" => ["bootstrap_unlocked" => true, "db_pass" => "old-pass", "custom_key" => "kept"],
			"production" => ["db_host" => "prod-host", "db_pass" => "prod-pass"],
		]);
		$this->VerifiedSession();
		$form = $this->Start()->Steps()->ConfigurationForm();
		$this->assertFalse($form["environmentEditable"]);
		$this->assertSame("dev", $form["environment"]);
		$this->assertSame("old-pass", $form["values"]["db_pass"], "the password is shown");
		$this->assertStringNotContainsString('type="password"', $this->Render($this->Start()->Handle("GET", ["step" => "configuration"])));

		$rs = $this->Start()->Steps()->SaveConfiguration($this->ValidConfigForm(["environment" => "production", "db_pass" => "new-pass"]));
		$this->assertTrue($rs["saved"], json_encode($rs["errors"]));
		$this->assertSame("dev", $rs["environment"], "the environment can't change");
		$config = $this->ReadConfig();
		$this->assertSame(["use_environment" => "dev"], $config["general"]);
		$this->assertSame(["db_host" => "prod-host", "db_pass" => "prod-pass"], $config["production"]);
		$this->assertSame("new-pass", $config["dev"]["db_pass"]);
		$this->assertSame("kept", $config["dev"]["custom_key"]);
		$this->assertSame("app_db", $config["dev"]["db_name"]);
	}

	function testSavingChangesNoOtherValue() {
		TestsHelper::Print("testing the Configuration step and Finish leave \"false\", \"0\", \"no\"... as they are, in every section...");
		$words = ["simulate" => "false", "w_true" => "true", "w_yes" => "yes", "w_no" => "no", "w_zero" => "0", "quote" => "se\\\"cret", "literal" => "\\\${HOME}"];
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true] + $words, "production" => ["bootstrap_unlocked" => true] + $words]);
		$words = ["quote" => "se\"cret", "literal" => "\${HOME}"] + $words;
		$this->assertEquals($words, array_intersect_key($this->ReadConfig()["dev"], $words));
		$this->VerifiedSession();
		$rs = $this->Start()->Steps()->SaveConfiguration($this->ValidConfigForm());
		$this->assertTrue($rs["saved"], json_encode($rs["errors"]));
		$config = $this->ReadConfig();
		$this->assertEquals($words, array_intersect_key($config["dev"], $words));
		$this->assertEquals($words, array_intersect_key($config["production"], $words));
		$rs = $this->Start()->Steps()->SaveConfiguration($this->ValidConfigForm(["db_pass" => "p\"\${x}"]));
		$this->assertTrue($rs["saved"], json_encode($rs["errors"]));
		$this->assertSame("p\"\${x}", $this->ReadConfig()["dev"]["db_pass"], "saved as typed");

		$this->Start()->Steps()->Finish(true);
		$config = $this->ReadConfig();
		$this->assertEquals($words, array_intersect_key($config["dev"], $words));
		$this->assertEquals($words, $config["production"]);
	}

	function testValuesThatCantBeStoredAreRejected() {
		TestsHelper::Print("testing the Configuration step rejects line breaks and values that aren't text...");
		$this->VerifiedSession();
		$steps = $this->Start()->Steps();
		foreach(["db_pass" => "a\nb", "db_name" => "a\nb", "db_user" => "a\rb", "jwt_key" => ["x"]] as $field => $value) {
			$rs = $steps->SaveConfiguration($this->ValidConfigForm([$field => $value]));
			$this->assertFalse($rs["saved"], $field);
			$this->assertArrayHasKey($field, $rs["errors"], $field);
			$this->assertFileDoesNotExist($this->root."/configs/magrathea.conf", $field);
		}
		$this->assertSame("a\nb", $steps->SaveConfiguration($this->ValidConfigForm(["db_pass" => "a\nb"]))["values"]["db_pass"], "the password is sent back as typed");
	}

	function testOtherInvalidValues() {
		TestsHelper::Print("testing the Configuration step: timezone outside the list, port, environment, partial database...");
		$this->VerifiedSession();
		$steps = $this->Start()->Steps();
		$cases = [
			["timezone", ["timezone" => "Mars/Olympus_Mons"]],
			["timezone", ["timezone" => ""]],
			["db_port", ["db_port" => "70000"]],
			["db_port", ["db_port" => "33a"]],
			["environment", ["environment" => "general"]],
			["environment", ["environment" => "my env"]],
			["environment", ["environment" => "../x"]],
			["db_name", ["db_name" => ""]],
			["app_url", ["app_url" => "javascript:alert(1)"]],
		];
		foreach($cases as [$field, $overrides]) {
			$rs = $steps->SaveConfiguration($this->ValidConfigForm($overrides));
			$this->assertFalse($rs["saved"], json_encode($overrides));
			$this->assertArrayHasKey($field, $rs["errors"], json_encode($overrides));
		}
		$this->assertFileDoesNotExist($this->root."/configs/magrathea.conf");
		// no database at all is fine
		$rs = $steps->SaveConfiguration($this->ValidConfigForm(["db_host" => "", "db_name" => "", "db_user" => "", "db_pass" => "", "db_port" => ""]));
		$this->assertTrue($rs["saved"], json_encode($rs["errors"]));
	}

	// 3. DATABASE

	function testDatabaseStepShowsTheCredentialsWithoutConnecting() {
		TestsHelper::Print("testing the Database step: shows the credentials (environment variables resolved) and doesn't connect...");
		$this->VerifiedSession();
		$this->assertTrue($this->Start()->Steps()->Database()["needsConfig"]);
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true]]);
		$rs = $this->Start()->Steps()->Database();
		$this->assertFalse($rs["configured"], "no database in the config");
		$this->assertSame([null], array_unique(array_column($rs["credentials"], "raw")));

		putenv("MAGRATHEA_SETUP_TEST_PASS=env-s3cret");
		putenv("MAGRATHEA_SETUP_TEST_UNSET");
		try {
			$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true, "db_host" => "h", "db_name" => "app_db",
				"db_user" => "\$=MAGRATHEA_SETUP_TEST_UNSET", "db_pass" => "\$=MAGRATHEA_SETUP_TEST_PASS"]]);
			$rs = $this->Start()->Steps()->Database();
			$this->assertNull($rs["error"]);
			$rows = array_column($rs["credentials"], null, "key");
			$this->assertSame(Steps::DB_FIELDS, array_keys($rows));
			$this->assertSame(["key" => "db_host", "label" => "Database host", "raw" => "h", "env" => null, "value" => "h"], $rows["db_host"]);
			$this->assertSame(["raw" => "\$=MAGRATHEA_SETUP_TEST_PASS", "env" => "MAGRATHEA_SETUP_TEST_PASS", "value" => "env-s3cret"],
				array_intersect_key($rows["db_pass"], ["raw" => 1, "env" => 1, "value" => 1]));
			$this->assertSame("MAGRATHEA_SETUP_TEST_UNSET", $rows["db_user"]["env"]);
			$this->assertNull($rows["db_user"]["value"], "an unset variable");
			$this->assertNull($rows["db_port"]["raw"], "missing");
			$this->assertFalse($rs["configured"], "db_user reads an unset variable");
			$this->assertSame([["key" => "db_user", "env" => "MAGRATHEA_SETUP_TEST_UNSET"]], $rs["unset"], "db_pass isn't one of the required keys");
			$this->assertStringContainsString("`db_user` reads `MAGRATHEA_SETUP_TEST_UNSET`", $rs["unsetMessage"]);
			$this->assertSame([], $this->db->log, "opening the step doesn't connect");

			$html = $this->Render($this->Start()->Handle("GET", ["step" => "database"]));
			$this->assertStringContainsString("env-s3cret", $html, "the password is shown");
			$this->assertStringContainsString("MAGRATHEA_SETUP_TEST_PASS", $html);
			$this->assertStringContainsString("<code>db_user</code> reads <code>MAGRATHEA_SETUP_TEST_UNSET</code>", $html, "the unset variable is named");
			$this->assertStringNotContainsString("The config has no database", $html, "it has one: the variable is what's missing");
			$this->assertStringNotContainsString('value="connect-database"', $html, "no Connect without a user");
			$this->assertSame([], $this->db->log, "rendering doesn't connect either");

			putenv("MAGRATHEA_SETUP_TEST_UNSET=u");
			$rs = $this->Start()->Steps()->Database();
			$this->assertTrue($rs["configured"], "set: the database is usable");
			$this->assertSame([], $rs["unset"]);
			$this->assertNull($rs["unsetMessage"]);
			$this->assertStringContainsString('value="connect-database"', $this->Render($this->Start()->Handle("GET", ["step" => "database"])));
		} finally {
			putenv("MAGRATHEA_SETUP_TEST_PASS");
			putenv("MAGRATHEA_SETUP_TEST_UNSET");
		}
	}

	function testUnsetVariablesAreNamedOnEveryDatabaseStep() {
		TestsHelper::Print("testing Import, Admin, Tables and the actions name the unset variables instead of 'no database'...");
		$this->VerifiedSession();
		putenv("MAGRATHEA_SETUP_TEST_HOST");
		putenv("MAGRATHEA_SETUP_TEST_NAME=");
		try {
			$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true, "db_host" => "\$=MAGRATHEA_SETUP_TEST_HOST",
				"db_name" => "\$=MAGRATHEA_SETUP_TEST_NAME", "db_user" => "u"]]);
			$steps = $this->Start()->Steps();
			$expected = [["key" => "db_host", "env" => "MAGRATHEA_SETUP_TEST_HOST"], ["key" => "db_name", "env" => "MAGRATHEA_SETUP_TEST_NAME"]];
			foreach(["import" => $steps->Dumps(), "admin" => $steps->Admin(), "tables" => $steps->Tables()] as $step => $rs) {
				$this->assertFalse($rs["configured"], $step);
				$this->assertSame($expected, $rs["unset"], $step.": an empty variable counts as unset");
				$this->assertStringContainsString("`db_host` reads `MAGRATHEA_SETUP_TEST_HOST` and `db_name` reads `MAGRATHEA_SETUP_TEST_NAME`", $rs["unsetMessage"], $step);
				$html = $this->Render($this->Start()->Handle("GET", ["step" => $step]));
				$this->assertStringContainsString("<code>MAGRATHEA_SETUP_TEST_HOST</code>", $html, $step);
				$this->assertStringNotContainsString("The config has no database", $html, $step);
			}
			$this->assertSame([], $this->db->log, "no connection is tried");
			$page = $this->Post(["action" => "connect-database"]);
			$this->assertStringContainsString("`db_host` reads `MAGRATHEA_SETUP_TEST_HOST`", $page["error"], "the actions say it too");
			$this->assertSame([], $this->db->log);

			// a config without a database keeps its own message
			$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true]]);
			foreach(["import", "admin", "tables"] as $step) {
				$page = $this->Start()->Handle("GET", ["step" => $step]);
				$this->assertSame([], $page["data"]["unset"], $step);
				$this->assertNull($page["data"]["unsetMessage"], $step);
				$this->assertStringContainsString("The config has no database", $this->Render($page), $step);
			}
			$this->assertStringContainsString("The configuration has no database", $this->Post(["action" => "connect-database"])["error"]);
		} finally {
			putenv("MAGRATHEA_SETUP_TEST_NAME");
		}
	}

	function testDatabaseStepConnectsOnRequest() {
		TestsHelper::Print("testing the Database step's Connect: the connection, the timezone check, the tables...");
		$this->VerifiedSession();
		try {
			$this->Start()->Steps()->ConnectDatabase();
			$this->fail("connected without a config");
		} catch(MagratheaException $ex) {
			$this->assertStringContainsString("Save the configuration first", $ex->getMessage());
		}
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true, "db_host" => "h", "db_name" => "app_db", "db_user" => "u", "timezone" => "America/Sao_Paulo"]]);
		$this->db->tables = ["articles"];
		$page = $this->Post(["action" => "connect-database"]);
		$this->assertSame(200, $page["status"]);
		$this->assertSame("database", $page["step"]);
		$this->assertTrue($page["result"]["connected"]);
		$this->assertSame(["articles"], array_column($page["result"]["tables"], "name"));
		$this->assertNotEmpty($page["result"]["timezone"]);
		$this->assertSame("app_db", $page["data"]["database"]);
		$html = $this->Render($page);
		$this->assertStringContainsString("Connected to <b>app_db</b>", $html);
		$this->assertStringContainsString("has <b>1</b> table:", $html, "only the count: the Tables step lists them");
		$this->assertStringContainsString("?step=tables", $html);

		$this->db->connectError = "Access denied for user 'u'";
		$rs = $this->Start()->Steps()->ConnectDatabase();
		$this->assertFalse($rs["connected"]);
		$this->assertStringContainsString("Access denied", $rs["error"]);
	}

	// 3. STRUCTURE

	function testStructureStep() {
		TestsHelper::Print("testing the Structure step: the folders, without connecting or creating anything...");
		$this->VerifiedSession();
		$this->assertTrue($this->Start()->Steps()->Structure()["needsConfig"]);
		mkdir($this->root."/logs");
		mkdir($this->root."/backups");
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true, "db_host" => "h", "db_name" => "app_db", "db_user" => "u",
			"logs_path" => $this->root."/logs", "cache_path" => $this->root."/cache", "backups_path" => $this->root."/backups"]]);
		$rs = $this->Start()->Steps()->Structure();
		$this->assertFalse($rs["needsConfig"]);
		$this->assertSame(["folders"], array_values(array_unique(array_column($rs["findings"], "group"))));
		$messages = implode("\n", array_column($rs["findings"], "message"));
		$this->assertStringContainsString("Cache: `".$this->root."/cache` doesn't exist", $messages);
		$this->assertStringContainsString("Backups: `".$this->root."/backups` exists and is writable", $messages);
		$this->assertDirectoryDoesNotExist($this->root."/cache", "nothing is created");
		$this->assertSame([], $this->db->log, "nothing connects");
		$this->assertStringContainsString("<h2>Structure", $this->Render($this->Start()->Handle("GET", ["step" => "structure"])));
	}

	// 4. IMPORT

	function testImportStep() {
		TestsHelper::Print("testing the Import step: through DumpManager, the first error...");
		$this->VerifiedSession();
		try {
			$this->Start()->Steps()->Import("a.sql", "app_db");
			$this->fail("imported without a config");
		} catch(MagratheaException $ex) {
			$this->assertStringContainsString("Save the configuration first", $ex->getMessage());
		}
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true, "db_host" => "h", "db_name" => "app_db", "db_user" => "u", "backups_path" => $this->root]]);
		$this->dumps->importResult = ["status" => DumpManager::OK, "file" => "a.sql", "database" => "app_db", "error" => null,
			"result" => ["driver" => "php", "statements" => 12, "errors" => [["statement" => 3, "error" => "Table 'x' exists"], ["statement" => 5, "error" => "other"]]]];
		$page = $this->Post(["action" => "import-dump", "file" => "a.sql", "confirm" => "app_db", "driver" => "", "continue" => "1"]);
		$this->assertSame(["Import", "a.sql", "app_db", null, true], $this->dumps->calls[0]);
		$this->assertSame("statement 3: Table 'x' exists", $page["result"]["firstError"]);
		$html = $this->Render($page);
		$this->assertStringContainsString("12 statements ran", $html);
		$this->assertStringContainsString("Table &#039;x&#039; exists", $html);

		$this->assertStringContainsString("Upload a dump", $html);
		$this->assertStringContainsString("Paste SQL", $html);
		$this->assertStringContainsString("import-YYYYmmdd-His.sql", $html);

		$this->dumps->importResult = ["status" => DumpManager::OK, "file" => "import-20261113-101010.sql", "database" => "app_db", "error" => null,
			"result" => ["driver" => "php", "statements" => 2], "temporary" => false];
		$page = $this->Post(["action" => "upload-dump", "confirm" => "app_db", "driver" => "php"], ["step" => "import"]);
		$this->assertSame(["ImportUpload", null, "app_db", "php", false], $this->dumps->calls[1]);
		$this->assertSame("upload", $page["result"]["source"]);
		$html = $this->Render($page);
		$this->assertStringContainsString("import-20261113-101010.sql", $html);
		$this->assertStringContainsString("saved in the backups folder", $html);

		$this->dumps->importResult = ["status" => DumpManager::CONFIRM, "file" => "import-20261113-101011.sql", "database" => "app_db", "error" => null, "result" => null, "temporary" => true];
		$page = $this->Post(["action" => "paste-sql", "sql" => "DROP TABLE </textarea>;", "confirm" => "", "continue" => "1"], ["step" => "import"]);
		$this->assertSame(["ImportSql", "DROP TABLE </textarea>;", "", null, true], $this->dumps->calls[2]);
		$this->assertSame("DROP TABLE </textarea>;", $page["result"]["sql"], "the SQL comes back to the form");
		$html = $this->Render($page);
		$this->assertStringContainsString("Nothing ran", $html);
		$this->assertStringContainsString("DROP TABLE &lt;/textarea&gt;;</textarea>", $html, "escaped, and the paste accordion is open");
		$this->assertMatchesRegularExpression('/<details class="accordion" name="import-source" open>\s*<summary>Paste SQL/', $html);
	}

	// 5. ADMIN

	function testInstallAdminOnlyWhenMissing() {
		TestsHelper::Print("testing the Admin step installs the tables only when _magrathea_config is missing...");
		$this->VerifiedSession();
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true, "db_host" => "h", "db_name" => "app_db", "db_user" => "u"]]);
		$this->install->rows = [["query" => "CREATE TABLE a", "success" => true, "result" => []], ["query" => "CREATE TABLE b", "success" => false, "result" => "boom"]];
		$rs = $this->Start()->Steps()->InstallAdmin();
		$this->assertSame(2, $rs["queries"]);
		$this->assertSame([["query" => "CREATE TABLE b", "error" => "boom"]], $rs["errors"]);
		$this->db->tables = [ProjectCheck::ADMIN_TABLE];
		$page = $this->Post(["action" => "install-admin"]);
		$this->assertStringContainsString("already installed", $page["error"]);
		$this->assertCount(1, $this->install->calls);
	}

	function testCanCreateFirstUserGuardsTheFirstUser() {
		TestsHelper::Print("testing the Admin step: CanCreateFirstUser() guards the first super admin, 12+ characters...");
		$this->VerifiedSession();
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true, "db_host" => "h", "db_name" => "app_db", "db_user" => "u"]]);
		$this->db->tables = [ProjectCheck::ADMIN_TABLE];
		$steps = $this->Start()->Steps();
		$this->assertTrue($steps->Admin()["canCreateFirstUser"]);

		$this->assertArrayHasKey("email", $steps->CreateAdmin("not-an-email", "123456789012")["errors"]);
		$short = $steps->CreateAdmin("a@b.com", "12345678901");
		$this->assertArrayHasKey("password", $short["errors"]);
		$this->assertSame("12345678901", $short["password"], "the typed password is given back");
		$this->assertArrayHasKey("password", $steps->CreateAdmin("a@b.com", ["x"])["errors"]);

		$generated = $steps->GeneratePassword(" admin@example.com ");
		$this->assertFalse($generated["created"]);
		$this->assertSame("admin@example.com", $generated["email"]);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{'.(Steps::GENERATED_BYTES * 2).'}$/', $generated["password"]);
		$this->assertGreaterThanOrEqual(Steps::MIN_PASSWORD, strlen($generated["password"]));
		$this->assertNotSame($generated["password"], $steps->GeneratePassword(null)["password"]);
		$this->assertSame([], $this->install->calls);

		$rs = $steps->CreateAdmin(" admin@example.com ", "a long password");
		$this->assertTrue($rs["created"]);
		$this->assertSame([["CreateFirstUser", "admin@example.com", "a long password"]], $this->install->calls);

		$this->admin->users = 1;
		$this->assertFalse($steps->Admin()["canCreateFirstUser"]);
		try {
			$steps->CreateAdmin("other@example.com", "a long password");
			$this->fail("created a second first user");
		} catch(MagratheaException $ex) {
			$this->assertStringContainsString("already has users", $ex->getMessage());
		}
		$this->assertCount(1, $this->install->calls);
	}

	function testTheAdminStepListsSuperAdminsAndResetsTheirPasswords() {
		TestsHelper::Print("testing the Admin step: super admins listed, passwords reset (typed or generated), others refused...");
		$this->VerifiedSession();
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true, "db_host" => "h", "db_name" => "app_db", "db_user" => "u"]]);
		$this->db->tables = [ProjectCheck::ADMIN_TABLE];
		SetupFakeUserControl::$users = [
			SetupFakeUserControl::User(5, "<b>late</b>@example.com", Steps::SUPER_ADMIN_ROLE, false),
			SetupFakeUserControl::User(2, "root@example.com", Steps::SUPER_ADMIN_ROLE, true, "2026-11-01 10:00:00"),
			SetupFakeUserControl::User(3, "editor@example.com", 2),
		];
		$steps = $this->Start()->Steps();

		$this->assertSame([], $steps->Admin()["superAdmins"], "no list while the first user can still be created");
		$this->admin->users = 3;
		$this->assertSame([
			["id" => 2, "email" => "root@example.com", "active" => true, "last_login" => "2026-11-01 10:00:00"],
			["id" => 5, "email" => "<b>late</b>@example.com", "active" => false, "last_login" => null],
		], $steps->Admin()["superAdmins"]);

		$html = $this->Render($this->Start()->Handle("GET", ["step" => "admin"]));
		$this->assertStringContainsString("root@example.com", $html);
		$this->assertStringContainsString("&lt;b&gt;late&lt;/b&gt;@example.com", $html, "escaped");
		$this->assertStringNotContainsString("editor@example.com", $html, "only super admins");
		$this->assertStringContainsString('value="reset-password"', $html);

		$short = $steps->ResetPassword("2", "too short");
		$this->assertFalse($short["reset"]);
		$this->assertArrayHasKey("password", $short["errors"]);
		$this->assertSame("too short", $short["password"], "the typed password is given back");
		$this->assertSame([], $this->users->calls);

		$typed = $steps->ResetPassword("2", "a long password");
		$this->assertTrue($typed["reset"]);
		$this->assertFalse($typed["generated"]);
		$this->assertSame([["SetNewPassword", "root@example.com", "a long password"]], $this->users->calls);

		$page = $this->Post(["action" => "reset-password", "id" => "5", "password" => ""]);
		$this->assertNull($page["error"]);
		$generated = $page["result"];
		$this->assertTrue($generated["generated"]);
		$this->assertFalse($generated["active"]);
		$this->assertMatchesRegularExpression('/^[0-9a-f]{'.(Steps::GENERATED_BYTES * 2).'}$/', $generated["password"]);
		$this->assertSame(["SetNewPassword", "<b>late</b>@example.com", $generated["password"]], $this->users->calls[1]);
		$html = $this->Render($page);
		$this->assertStringContainsString($generated["password"], $html, "shown once");
		$this->assertStringContainsString("inactive", $html);

		foreach([3, 99, "x", null, "-1"] as $id) {
			try {
				$steps->ResetPassword($id, "a long password");
				$this->fail("reset the password of [".var_export($id, true)."]");
			} catch(MagratheaException $ex) {
				$this->assertStringContainsString("no super admin", $ex->getMessage());
			}
		}
		$this->users->saveResult = ["success" => false];
		try {
			$steps->ResetPassword(2, "a long password");
			$this->fail("a failed save was reported as reset");
		} catch(MagratheaException $ex) {
			$this->assertStringContainsString("couldn't be saved", $ex->getMessage());
		}
		$this->assertCount(3, $this->users->calls);
	}

	// 6. TABLES

	function testTablesStepListsTheTablesAndTheirColumns() {
		TestsHelper::Print("testing the Tables step: the tables the config reads, with their columns...");
		$this->VerifiedSession();
		$rs = $this->Start()->Steps()->Tables();
		$this->assertTrue($rs["needsConfig"]);
		$this->assertSame([], $this->db->log, "no config: no connection");

		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true]]);
		$rs = $this->Start()->Steps()->Tables();
		$this->assertFalse($rs["configured"]);
		$this->assertSame([], $this->db->log, "no database: no connection");

		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true, "db_host" => "h", "db_name" => "app_db", "db_user" => "u"]]);
		$this->db->tables = ["articles", ProjectCheck::ADMIN_TABLE];
		$this->db->columns = ["articles" => [
			["name" => "id", "type" => "int(10) unsigned", "nullable" => "NO", "default" => null, "extra" => "auto_increment", "key" => "PRI"],
			["name" => "title", "type" => "varchar(255)", "nullable" => "YES", "default" => "<b>x</b>", "extra" => "", "key" => ""],
		]];
		$page = $this->Start()->Handle("GET", ["step" => "tables"]);
		$this->assertSame(200, $page["status"]);
		$this->assertNull($page["error"]);
		$rs = $page["data"];
		$this->assertTrue($rs["connected"]);
		$this->assertSame("app_db", $rs["database"]);
		$this->assertSame(["articles", ProjectCheck::ADMIN_TABLE], array_column($rs["tables"], "name"));
		$this->assertSame([false, true], array_column($rs["tables"], "framework"));
		$this->assertSame(["id", "title"], array_column($rs["tables"][0]["columns"], "name"));
		$this->assertFalse($rs["tables"][0]["columns"][0]["nullable"]);
		$this->assertTrue($rs["tables"][0]["columns"][1]["nullable"]);
		$this->assertSame(["int", "string"], array_column($rs["tables"][0]["columns"], "magrathea_type"));
		$this->assertSame([], $rs["tables"][1]["columns"]);
		$html = $this->Render($page);
		$this->assertStringContainsString("<h2>Tables</h2>", $html);
		$this->assertStringContainsString("varchar(255)", $html);
		$this->assertStringContainsString("&lt;b&gt;x&lt;/b&gt;", $html, "defaults are escaped");
		$this->assertStringNotContainsString("<b>x</b>", $html);
		$this->assertStringNotContainsString("admin's tables aren't installed", $html);

		$this->db->tables = [];
		$html = $this->Render($this->Start()->Handle("GET", ["step" => "tables"]));
		$this->assertStringContainsString("The database has no tables", $html);

		$this->db->tables = ["articles"];
		$this->db->columnsError = "boom";
		$rs = $this->Start()->Steps()->Tables();
		$this->assertSame(["articles"], array_column($rs["tables"], "name"), "a table whose columns fail stays listed");
		$this->assertSame("boom", $rs["tables"][0]["columnsError"]);
		$html = $this->Render($this->Start()->Handle("GET", ["step" => "tables"]));
		$this->assertStringContainsString("Can't read the columns", $html);
		$this->assertStringContainsString("admin's tables aren't installed", $html);

		$this->db->connectError = "Access denied for user 'u'";
		$rs = $this->Start()->Steps()->Tables();
		$this->assertFalse($rs["connected"]);
		$this->assertStringContainsString("Access denied", $rs["error"]);
		$this->assertSame([], $rs["tables"]);
	}

	// 7. FINISH

	function testFinishRemovesTheFlagAndTheToken() {
		TestsHelper::Print("testing Finish: removes bootstrap_unlocked outside dev, deletes the token, ends the session...");
		$this->WriteConfig([
			"dev" => ["bootstrap_unlocked" => true, "db_host" => "d"],
			"production" => ["bootstrap_unlocked" => true, "db_host" => "p"],
			"staging" => ["db_host" => "s"],
		], "production");
		$this->VerifiedSession();
		$form = $this->Start()->Steps()->FinishForm();
		$this->assertSame(["dev", "production"], $form["unlocked"]);
		$this->assertTrue($form["canKeepDev"]);

		$page = $this->Post(["action" => "finish", "keep_unlocked" => "1"]);
		$this->assertSame(["production"], $page["result"]["removed"]);
		$this->assertSame(["dev"], $page["result"]["kept"]);
		$this->assertTrue($page["result"]["tokenDeleted"]);
		$config = $this->ReadConfig();
		$this->assertArrayNotHasKey("bootstrap_unlocked", $config["production"]);
		$this->assertSame("1", $config["dev"]["bootstrap_unlocked"]);
		$this->assertSame("p", $config["production"]["db_host"]);
		$this->assertFileDoesNotExist($this->root."/configs/.setup-token");
		$this->assertArrayNotHasKey(Start::SESSION_KEY, $_SESSION);
		$this->assertFalse($this->Start()->IsVerified());
		$this->assertStringContainsString("Deleted the token", $this->Render($page));
		// production is locked now
		$this->assertSame("locked", $this->Start()->Handle("GET")["view"]);
	}

	function testFinishRemovesDevsFlagUnlessKept() {
		TestsHelper::Print("testing Finish removes [dev]'s flag too unless it's kept...");
		$this->WriteConfig(["dev" => ["bootstrap_unlocked" => true]]);
		$this->VerifiedSession();
		$rs = $this->Start()->Steps()->Finish(false);
		$this->assertSame(["dev"], $rs["removed"]);
		$this->assertArrayNotHasKey("bootstrap_unlocked", $this->ReadConfig()["dev"]);
		$this->assertSame(Start::LOCKED, $this->Start()->Mode());
	}

}
