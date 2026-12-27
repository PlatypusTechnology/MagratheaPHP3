<?php

use Magrathea\Admin\AdminCsrf;
use Magrathea\Admin\AdminManager;
use Magrathea\Admin\ConfigEditor;
use Magrathea\Admin\Features\User\AdminUser;
use Magrathea\Config;
use Magrathea\ConfigFile;
use Magrathea\Exceptions\MagratheaConfigException;
use Magrathea\Tests\TestsHelper;

// a fresh Config (the singleton's own instance is shared by the whole suite)
class ConfigPageTestConfig extends Config {}

// records the admin log instead of writing it to the database; a logged-in user for the page's header
class ConfigPageTestManager extends AdminManager {
	public $logs = [];
	public function Log($action, $victim=null, $data=null, $user_id=false): void {
		$this->logs[] = [$action, $victim, $data];
	}
	public function GetLoggedUser(): AdminUser | null {
		$user = new AdminUser();
		$user->role_id = 1;
		$user->email = "admin@example.com";
		return $user;
	}
}

class adminConfigPageTest extends \PHPUnit\Framework\TestCase {

	// what 2.3.0 to 3.0.1 left behind: the form's fields saved as keys
	const DAMAGED = <<<'INI'
[general]
	use_environment = "production"

[production]
	db_host = "localhost"
	db_name = "app"
	magrathea_csrf_token = "0123staletoken"
	magrathea-action = "config-save"
	magrathea-submit = "config-save"

[staging]
	db_host = "staging.local"
	magrathea_csrf_token = "0123staletoken"

INI;

	private $root;
	private $file;
	private $previousConfig;
	private $previousManager;
	private $previousSession;
	private $manager;

	protected function setUp(): void {
		parent::setUp();
		$this->root = sys_get_temp_dir()."/magrathea-config-page-test-".getmypid();
		system('rm -rf -- '.escapeshellarg($this->root));
		mkdir($this->root, 0777, true);
		$this->file = $this->root."/magrathea.conf";
		file_put_contents($this->file, self::DAMAGED);

		$this->previousConfig = Config::Instance();
		$config = ConfigPageTestConfig::Instance();
		$config->SetConfig(null)->SetEnvironment(null)->SetPath($this->root)->SetConfigFile("magrathea.conf");
		Config::MockClass($config);

		$this->previousManager = AdminManager::Instance();
		$this->manager = ConfigPageTestManager::Instance();
		$this->manager->logs = [];
		AdminManager::MockClass($this->manager);

		$this->previousSession = $_SESSION ?? null;
		$_SESSION = [];
		$_GET = [];
		$_POST = [];
	}
	protected function tearDown(): void {
		Config::MockClass($this->previousConfig);
		AdminManager::MockClass($this->previousManager);
		if($this->previousSession === null) unset($_SESSION);
		else $_SESSION = $this->previousSession;
		$_GET = [];
		$_POST = [];
		system('rm -rf -- '.escapeshellarg($this->root));
		parent::tearDown();
	}

	private function Editor(): ConfigEditor {
		return new ConfigEditor((new ConfigFile())->SetPath($this->root)->SetFile("magrathea.conf"));
	}
	private function ReadFile(): array {
		return parse_ini_file($this->file, true);
	}
	private function RenderPage(): string {
		ob_start();
		try {
			include(__DIR__."/../../Admin/views/pages/config.php");
		} finally {
			$output = ob_get_clean();
		}
		return $output;
	}
	private function AssertNoReservedNames(array $config) {
		foreach($config as $section => $values) {
			foreach(ConfigEditor::RESERVED as $reserved) {
				$this->assertArrayNotHasKey($reserved, $values, "[".$section."] ".$reserved);
			}
		}
	}
	// the form a browser would post for [production]: every field, the reserved ones included
	private function ProductionPost(array $values = []): array {
		return array_merge([
			"db_host" => "localhost",
			"db_name" => "app",
			"magrathea_csrf_token" => "the-session-token",
			"magrathea-action" => "config-save",
			"magrathea-submit" => "config-save",
			"magrathea_use_environment" => "production",
		], $values);
	}

	function testFieldsHideReservedNames() {
		TestsHelper::Print("testing the Config page doesn't show the form's own fields as config keys...");
		$editor = $this->Editor();
		$this->assertSame(["db_host" => "localhost", "db_name" => "app"], $editor->Fields("production"));
		$this->assertSame(["db_host" => "staging.local"], $editor->Fields("staging"));
		$this->assertSame(["use_environment" => "production"], $editor->Fields("general"));
		foreach(ConfigEditor::RESERVED as $reserved) $this->assertTrue(ConfigEditor::IsReserved($reserved), $reserved);
		$this->assertFalse(ConfigEditor::IsReserved("db_host"));
	}

	function testSaveWritesOnlyTheSectionsOwnKeys() {
		TestsHelper::Print("testing a Config save writes the section's own keys, never the form's fields or new keys...");
		$saved = $this->Editor()->Save("production", $this->ProductionPost(["db_host" => "db.example.com", "added_key" => "x"]));
		$this->assertSame(["db_host" => "db.example.com", "db_name" => "app"], $saved["values"]);
		$config = $this->ReadFile();
		$this->assertSame(["db_host" => "db.example.com", "db_name" => "app"], $config["production"]);
		$this->assertStringNotContainsString("the-session-token", file_get_contents($this->file));
		$this->assertStringNotContainsString("added_key", file_get_contents($this->file));
	}

	function testSaveCleansADamagedFile() {
		TestsHelper::Print("testing one Config save drops the reserved names from every section...");
		$saved = $this->Editor()->Save("production", $this->ProductionPost());
		$this->assertSame([
			"production" => ["magrathea_csrf_token", "magrathea-action", "magrathea-submit"],
			"staging" => ["magrathea_csrf_token"],
		], $saved["cleaned"]);
		$config = $this->ReadFile();
		$this->AssertNoReservedNames($config);
		$this->assertStringNotContainsString("0123staletoken", file_get_contents($this->file));
		$this->assertSame(["use_environment" => "production"], $config["general"]);
		$this->assertSame(["db_host" => "localhost", "db_name" => "app"], $config["production"]);
		$this->assertSame(["db_host" => "staging.local"], $config["staging"]);
		// keys go, sections never do
		$this->assertSame(["general", "production", "staging"], array_keys($config));
	}

	function testUnpostedAndNonStringValuesKeepTheirValue() {
		TestsHelper::Print("testing a Config save keeps a key that wasn't posted as a string...");
		$saved = $this->Editor()->Save("production", ["db_host" => ["x"], "magrathea_use_environment" => "production"]);
		$this->assertSame(["db_host" => "localhost", "db_name" => "app"], $saved["values"]);
		$this->assertSame([], $saved["changed"]);
		$this->assertSame(["db_host" => "localhost", "db_name" => "app"], $this->ReadFile()["production"]);
	}

	function testSaveReportsWhatItDid() {
		TestsHelper::Print("testing a Config save returns the file, the section, its values and the changed key names...");
		$saved = $this->Editor()->Save("production", $this->ProductionPost(["db_name" => "app2"]));
		$this->assertSame(["file", "section", "values", "changed", "cleaned"], array_keys($saved));
		$this->assertSame("magrathea.conf", $saved["file"]);
		$this->assertSame("production", $saved["section"]);
		$this->assertSame(["db_host" => "localhost", "db_name" => "app2"], $saved["values"]);
		$this->assertSame(["db_name"], $saved["changed"]);
	}

	function testUnstorableChangedValuesAreRefused() {
		TestsHelper::Print("testing a Config save refuses a changed value the file can't hold, naming the key, writing nothing...");
		$editor = $this->Editor();
		foreach(["se\ncret", "se\rcret", "se\"\ncret"] as $value) {
			try {
				$editor->Save("production", $this->ProductionPost(["db_name" => "app2", "db_host" => $value]));
				$this->fail("saved ".var_export($value, true));
			} catch(MagratheaConfigException $ex) {
				$this->assertSame("Not saved: db_host ".ConfigEditor::NOT_STORABLE.".", $ex->getMessage(), var_export($value, true));
			}
			$this->assertSame(self::DAMAGED, file_get_contents($this->file), var_export($value, true));
		}
		// anything else is text, saved as typed: words that look like booleans, quotes, `${…}`
		foreach(["yes", "no", "true", "false", "0", 'se"cret', '${HOME}'] as $value) {
			$editor->Save("production", $this->ProductionPost(["db_host" => $value]));
			$this->assertSame($value, $this->ReadFile()["production"]["db_host"]);
		}
		$saved = $editor->Save("production", $this->ProductionPost(["db_host" => "1", "db_name" => ""]));
		$this->assertSame(["db_host", "db_name"], $saved["changed"]);
		$this->assertSame(["db_host" => "1", "db_name" => ""], $this->ReadFile()["production"]);
	}

	function testSavingAKeyChangesNoOtherValueInAnySection() {
		TestsHelper::Print("testing a Config save of one key leaves every other \"false\", \"0\", \"no\"... in the file as it is...");
		$words = "\tsimulate = \"false\"\n\tw_true = \"true\"\n\tw_yes = \"yes\"\n\tw_no = \"no\"\n\tw_zero = \"0\"\n";
		file_put_contents($this->file, "[general]\n\tuse_environment = \"production\"\n"
			."[production]\n\tdb_name = \"app\"\n".$words."[staging]\n".$words);
		$before = $this->ReadFile();
		$this->assertSame("false", $before["production"]["simulate"]);
		// as the browser does: every field of the section is posted
		$saved = $this->Editor()->Save("production", ["db_name" => "app2"] + $before["production"]);
		$this->assertSame(["db_name"], $saved["changed"]);
		$after = $this->ReadFile();
		$this->assertSame("false", $after["production"]["simulate"]);
		$this->assertSame("false", $after["staging"]["simulate"]);
		$before["production"]["db_name"] = "app2";
		$this->assertSame($before, $after);
	}

	function testAnArrayKeyIsShownReadOnlyAndKept() {
		TestsHelper::Print("testing a Config save keeps a key with several values (`key[] = ...`), whatever its box posts...");
		file_put_contents($this->file, "[general]\n\tuse_environment = \"production\"\n[production]\n\tdb_name = \"app\"\n\thosts[] = \"a\"\n\thosts[] = \"0\"\n");
		$_GET["env"] = "production";
		$output = $this->RenderPage();
		$this->assertMatchesRegularExpression('/<input type="text" readonly name="hosts"[^>]*value="a, 0"/', $output);
		$saved = $this->Editor()->Save("production", ["db_name" => "app2", "hosts" => "a, 0"]);
		$this->assertSame(["db_name"], $saved["changed"]);
		$this->assertSame(["db_name" => "app2", "hosts" => ["a", "0"]], $this->ReadFile()["production"]);
	}

	function testPageSaysValuesAreText() {
		TestsHelper::Print("testing the Config page says values are saved as text, and that a save loses the comments...");
		$_GET["env"] = "production";
		$this->assertStringContainsString("Values are saved as text, exactly as typed", $output = $this->RenderPage());
		$this->assertStringContainsString("comments in it are lost", $output);
	}

	function testUnchangedQuotesAndLiteralsAreKept() {
		TestsHelper::Print("testing a Config save keeps a hand-written value with a quote or a literal \${...}, anywhere in the file...");
		file_put_contents($this->file, self::DAMAGED."[mail]\n\tsmtp_pass = 'se\"cret'\n\tliteral = '\${HOME}'\n");
		$this->Editor()->Save("production", $this->ProductionPost(["db_name" => "app2"]));
		$this->assertSame(["smtp_pass" => 'se"cret', "literal" => '${HOME}'], $this->ReadFile()["mail"]);
		$this->assertSame("app2", $this->ReadFile()["production"]["db_name"]);
	}

	function testAValueThatWouldBreakTheFileIsRefusedEvenUnchanged() {
		TestsHelper::Print("testing a Config save refuses to rewrite a value the file can't hold, anywhere in it...");
		$handWritten = self::DAMAGED."[mail]\n\tsmtp_pass = 'se\"\ncret'\n";
		file_put_contents($this->file, $handWritten);
		$this->assertSame("se\"\ncret", $this->ReadFile()["mail"]["smtp_pass"]);
		try {
			$this->Editor()->Save("production", $this->ProductionPost());
			$this->fail("saved");
		} catch(MagratheaConfigException $ex) {
			$this->assertStringContainsString("`smtp_pass`", $ex->getMessage());
			$this->assertStringNotContainsString("cret", $ex->getMessage());
		}
		$this->assertSame($handWritten, file_get_contents($this->file));
	}

	function testUnknownEnvironmentIsRefused() {
		TestsHelper::Print("testing a Config save refuses an environment that isn't in the file, and writes nothing...");
		$editor = $this->Editor();
		foreach(["nope", "", null, ["production"], 5, "production/db_host"] as $section) {
			$this->assertFalse($editor->HasSection($section), var_export($section, true));
			try {
				$editor->Save($section, ["db_host" => "x", "magrathea_csrf_token" => "t"]);
				$this->fail("saved ".var_export($section, true));
			} catch(MagratheaConfigException $ex) {
				$this->assertStringContainsString(is_string($section) && $section !== "" ? "[".$section."] isn't in magrathea.conf" : "No environment", $ex->getMessage());
			}
			$this->assertSame(self::DAMAGED, file_get_contents($this->file), var_export($section, true));
		}
		$this->expectException(MagratheaConfigException::class);
		$editor->Fields("nope");
	}

	function testPageShowsNoReservedFieldsAndTheTokenLast() {
		TestsHelper::Print("testing the Config page renders a damaged section without the stale token...");
		$token = AdminCsrf::Instance()->GetToken();
		$_GET["env"] = "production";
		$output = $this->RenderPage();
		$this->assertStringNotContainsString("0123staletoken", $output);
		$this->assertSame(1, substr_count($output, 'name="db_host"'));
		$this->assertSame(1, substr_count($output, 'name="magrathea-action"'));
		$this->assertSame(1, substr_count($output, 'name="magrathea_use_environment"'));
		// one token per form (the environment select's and the config's), both the session's, both the form's last field
		preg_match_all('/<input[^>]*name="magrathea_csrf_token"[^>]*>/', $output, $tokens);
		$this->assertCount(2, $tokens[0]);
		foreach($tokens[0] as $input) $this->assertStringContainsString('value="'.$token.'"', $input);
		foreach(explode("</form>", $output, -1) as $form) {
			$this->assertMatchesRegularExpression('/name="magrathea_csrf_token" value="'.$token.'" \/>\s*$/', $form);
		}
	}

	function testPageRefusesAnUnknownEnvironment() {
		TestsHelper::Print("testing the Config page shows an error, not an empty form, for an unknown ?env=...");
		$_GET["env"] = "<b>nope</b>";
		$output = $this->RenderPage();
		$this->assertStringContainsString("Unknown environment", $output);
		$this->assertStringContainsString("Environment [&lt;b&gt;nope&lt;/b&gt;] isn't in the config file", $output);
		$this->assertStringNotContainsString("<b>nope</b>", $output);
		$this->assertStringNotContainsString('name="magrathea-action"', $output);
	}

	function testPageSaveRefusesAnUnknownEnvironment() {
		TestsHelper::Print("testing a Config page save for an unknown environment shows an error and creates no section...");
		$_GET["env"] = "missing";
		$_POST = ["db_host" => "x", "magrathea_csrf_token" => "t", "magrathea-action" => "config-save", "magrathea_use_environment" => "missing"];
		$output = $this->RenderPage();
		// escaped, as the alert prints HTML
		$this->assertStringContainsString("Environment [missing] isn&#039;t in magrathea.conf", $output);
		$this->assertStringNotContainsString("Config saved", $output);
		$this->assertSame(self::DAMAGED, file_get_contents($this->file));
		$this->assertSame([], $this->manager->logs);
	}

	function testPageSaveCleansTheFile() {
		TestsHelper::Print("testing a Config page save writes the section and cleans the file...");
		$_GET["env"] = "production";
		$_POST = $this->ProductionPost(["db_name" => "app2"]);
		$output = $this->RenderPage();
		$this->assertStringContainsString("Config saved", $output);
		$config = $this->ReadFile();
		$this->AssertNoReservedNames($config);
		$this->assertSame(["db_host" => "localhost", "db_name" => "app2"], $config["production"]);
		// the page shows what was saved
		$this->assertMatchesRegularExpression('/name="db_name"[^>]*value="app2"|value="app2"[^>]*name="db_name"/', $output);
		// the admin log gets names only: never a value (they're passwords and keys)
		$this->assertCount(1, $this->manager->logs);
		[$action, $victim, $data] = $this->manager->logs[0];
		$this->assertSame("config file saved", $action);
		$this->assertSame("magrathea.conf", $victim);
		$this->assertSame([
			"section" => "production",
			"changed" => ["db_name"],
			"cleaned" => [
				"production" => ["magrathea_csrf_token", "magrathea-action", "magrathea-submit"],
				"staging" => ["magrathea_csrf_token"],
			],
		], $data);
		foreach(["localhost", "app2", "staging.local", "0123staletoken", "the-session-token"] as $value) {
			$this->assertStringNotContainsString($value, json_encode($data), $value);
		}
	}

	function testPageSaveShowsARefusedValue() {
		TestsHelper::Print("testing a Config page save with a value the file can't hold shows why and writes nothing...");
		$_GET["env"] = "production";
		$_POST = $this->ProductionPost(["db_host" => "local\nhost"]);
		$output = $this->RenderPage();
		$this->assertStringContainsString("Not saved: db_host can&#039;t be stored as written", $output);
		$this->assertStringNotContainsString("Config saved", $output);
		$this->assertSame(self::DAMAGED, file_get_contents($this->file));
		$this->assertSame([], $this->manager->logs);
	}

}
