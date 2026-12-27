<?php

use Magrathea\Tests\TestsManager;
use Magrathea\Tests\TestsHelper;
use Magrathea\Admin\AdminManager;
use Magrathea\Exceptions\MagratheaException;

// records the shell commands instead of running PHPUnit from inside PHPUnit
class RecordingTestsManager extends TestsManager {
	public array $commands = [];
	public array $exitCodes = [];
	public ?string $phpBinDir = null;
	protected function Execute(string $command): array {
		$this->commands[] = $command;
		$this->exitCode = array_shift($this->exitCodes) ?? 0;
		return ["ran"];
	}
	protected function PhpBinDir(): string {
		return $this->phpBinDir ?? parent::PhpBinDir();
	}
	public function Reset(): RecordingTestsManager {
		$this->commands = [];
		$this->exitCodes = [];
		$this->exitCode = null;
		$this->phpBinDir = null;
		// $tests is private to TestsManager
		\Closure::bind(function() { $this->tests = []; }, $this, TestsManager::class)();
		return $this;
	}
}

// the real Execute(), callable from the test
class ExecutingTestsManager extends TestsManager {
	public function Run(string $command): array {
		return $this->Execute($command);
	}
}

// a RecordingTestsManager that looks for PHPUnit in the given files
class CandidatesTestsManager extends RecordingTestsManager {
	public array $candidates = [];
	protected function PhpUnitCandidates(): array {
		return $this->candidates;
	}
	public function DefaultCandidates(): array {
		return parent::PhpUnitCandidates();
	}
}

// the page's header shows the logged user
class TestsPageAdminManager extends \Magrathea\Admin\AdminManager {
	public function GetLoggedUser(): \Magrathea\Admin\Features\User\AdminUser|null {
		$user = new \Magrathea\Admin\Features\User\AdminUser();
		$user->role_id = 1;
		return $user;
	}
}

class testsManagerTest extends \PHPUnit\Framework\TestCase {

	private RecordingTestsManager $manager;
	private string $root;

	protected function setUp(): void {
		parent::setUp();
		$this->manager = RecordingTestsManager::Instance()->Reset();
		$this->root = sys_get_temp_dir()."/magrathea-tests-manager-".bin2hex(random_bytes(4));
		mkdir($this->root."/tests/models", 0777, true);
		mkdir($this->root."/outside", 0777, true);
		file_put_contents($this->root."/tests/models/ArticleTest.php", "<?php class ArticleTest { function setUp() {} function testSave() {} function helper() {} }");
		file_put_contents($this->root."/tests/models/helpers.php", "<?php");
		file_put_contents($this->root."/outside/EvilTest.php", "<?php class EvilTest { function testEvil() {} }");
		symlink($this->root."/outside", $this->root."/tests/link");
	}

	protected function tearDown(): void {
		@unlink($this->root."/tests/link");
		@unlink($this->root."/tests/models/ArticleTest.php");
		@unlink($this->root."/tests/models/helpers.php");
		@unlink($this->root."/outside/EvilTest.php");
		@rmdir($this->root."/tests/models");
		@rmdir($this->root."/tests");
		@rmdir($this->root."/outside");
		@rmdir($this->root);
		parent::tearDown();
	}

	private function assertInvalidPath(\Closure $fn, string $message = "invalid test path") {
		try {
			$fn();
			$this->fail("expected MagratheaException");
		} catch(MagratheaException $ex) {
			$this->assertSame($message, $ex->getMessage());
		}
		$this->assertSame([], $this->manager->commands);
	}

	public function testAddTestKeepsGivenName() {
		TestsHelper::Print("Testing AddTest() keeps the name it's given");
		$this->manager->AddTest(["/app/tests/models"], "Models");
		$this->assertSame([["name" => "Models", "folders" => ["/app/tests/models"]]], $this->manager->GetTests());
	}

	public function testAddTestWithoutNameUsesFirstFolderName() {
		TestsHelper::Print("Testing AddTest() without a name uses the first folder's name");
		$this->manager->AddTest(["/app/tests/models/", "/app/tests/other"]);
		$this->manager->AddTest([]);
		$tests = $this->manager->GetTests();
		$this->assertSame("models", $tests[0]["name"]);
		$this->assertSame("", $tests[1]["name"]);
	}

	public function testRunAllTestsRunsEveryFolderInOrder() {
		TestsHelper::Print("Testing RunAllTests() runs every registered folder");
		$models = $this->root."/tests/models";
		$this->manager
			->AddTest([$this->root."/tests", $models], "first")
			->AddTest([$this->root."/outside"], "second");
		$response = $this->manager->RunAllTests();
		$this->assertCount(3, $this->manager->commands);
		$this->assertStringEndsWith(" ".escapeshellarg(realpath($this->root."/tests")), $this->manager->commands[0]);
		$this->assertStringEndsWith(" ".escapeshellarg(realpath($models)), $this->manager->commands[1]);
		$this->assertStringEndsWith(" ".escapeshellarg(realpath($this->root."/outside")), $this->manager->commands[2]);
		$this->assertSame([
			">> $ ".$this->manager->commands[0], "ran",
			">> $ ".$this->manager->commands[1], "ran",
			">> $ ".$this->manager->commands[2], "ran",
		], $response);
	}

	public function testRunAllTestsWithNoTests() {
		TestsHelper::Print("Testing RunAllTests() with nothing registered");
		$this->assertSame([], $this->manager->RunAllTests());
		$this->assertSame([], $this->manager->commands);
	}

	public function testRunsPathsInsideRegisteredFolders() {
		TestsHelper::Print("Testing the run methods accept registered folders and test files inside them");
		$this->manager->AddTest([$this->root."/tests"], "app");
		$file = $this->root."/tests/models/ArticleTest.php";
		$this->manager->RunFolder($this->root."/tests/models");
		$this->manager->RunFile($this->root."/tests/models/../models/ArticleTest.php");
		$this->manager->RunFunction($file, "testSave");
		$this->assertStringEndsWith(" ".escapeshellarg(realpath($this->root."/tests/models")), $this->manager->commands[0]);
		$this->assertStringEndsWith(" ".escapeshellarg(realpath($file)), $this->manager->commands[1]);
		$this->assertStringEndsWith(" --filter 'testSave' ".escapeshellarg(realpath($file)), $this->manager->commands[2]);
	}

	public function testRejectsPathsOutsideRegisteredFolders() {
		TestsHelper::Print("Testing the run methods reject paths outside the registered folders");
		$this->manager->AddTest([$this->root."/tests"], "app");
		$outside = $this->root."/outside/EvilTest.php";
		$this->assertInvalidPath(fn() => $this->manager->RunFolder($this->root."/outside"));
		$this->assertInvalidPath(fn() => $this->manager->RunFolder($this->root."/tests/../outside"));
		$this->assertInvalidPath(fn() => $this->manager->RunFile($outside));
		$this->assertInvalidPath(fn() => $this->manager->RunFile($this->root."/tests/link/EvilTest.php"));
		$this->assertInvalidPath(fn() => $this->manager->RunFunction($outside, "testEvil"));
		$this->assertInvalidPath(fn() => $this->manager->RunFolder($this->root."/tests/missing"));
		$this->assertInvalidPath(fn() => $this->manager->RunFolder(""));
		$this->assertInvalidPath(fn() => $this->manager->RunFolder(["/"]));
	}

	public function testRejectsShellInjection() {
		TestsHelper::Print("Testing the run methods don't pass shell metacharacters through");
		$this->manager->AddTest([$this->root."/tests"], "app");
		$file = $this->root."/tests/models/ArticleTest.php";
		$this->assertInvalidPath(fn() => $this->manager->RunFolder($this->root."/tests; touch /tmp/pwned"));
		$this->assertInvalidPath(fn() => $this->manager->RunFile($file." && id"));
		$this->assertInvalidPath(fn() => $this->manager->RunFunction($file, "testSave; id"), "invalid test function");
		$this->assertInvalidPath(fn() => $this->manager->RunFunction($file, "test.*"), "invalid test function");
	}

	public function testRunFileOnlyRunsTestFiles() {
		TestsHelper::Print("Testing RunFile()/RunFunction() only run *Test.php files");
		$this->manager->AddTest([$this->root."/tests"], "app");
		$this->assertInvalidPath(fn() => $this->manager->RunFile($this->root."/tests/models/helpers.php"));
		$this->assertInvalidPath(fn() => $this->manager->RunFile($this->root."/tests/models"));
		$this->assertInvalidPath(fn() => $this->manager->RunFunction($this->root."/tests/models/helpers.php", "testX"));
	}

	public function testListingIsLimitedToRegisteredFolders() {
		TestsHelper::Print("Testing GetTestsFromFolder()/GetMethodsFromTest() stay inside the registered folders");
		$this->manager->AddTest([$this->root."/tests"], "app");
		$this->assertSame(["ArticleTest.php"], array_values($this->manager->GetTestsFromFolder($this->root."/tests/models")));
		$this->assertSame(["testSave"], array_values($this->manager->GetMethodsFromTest($this->root."/tests/models/ArticleTest.php")));
		$this->assertInvalidPath(fn() => $this->manager->GetTestsFromFolder($this->root."/outside"));
		$this->assertInvalidPath(fn() => $this->manager->GetMethodsFromTest($this->root."/outside/EvilTest.php"));
		$this->assertInvalidPath(fn() => $this->manager->GetMethodsFromTest("/etc/passwd"));
	}

	public function testDefaultPhpUnitCandidates() {
		TestsHelper::Print("Testing PHPUnit is looked for in Composer's vendor/bin, then the framework's phpunit.phar");
		$candidates = CandidatesTestsManager::Instance()->DefaultCandidates();
		$vendor = dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2);
		$this->assertSame([$vendor."/bin/phpunit", dirname(__DIR__, 3)."/phpunit.phar"], $candidates);
	}

	public function testRunsTheFirstPhpUnitFound() {
		TestsHelper::Print("Testing the run methods use the first PHPUnit that exists");
		$manager = CandidatesTestsManager::Instance()->Reset();
		$manager->AddTest([$this->root."/tests"], "app");
		$bin = $this->root."/phpunit";
		$phar = $this->root."/phpunit.phar";
		$manager->phpBinDir = $this->root."/no-php";
		$php = "'php'";
		file_put_contents($phar, "");
		try {
			$manager->candidates = [$bin, $phar];
			$manager->RunFolder($this->root."/tests");
			$this->assertStringStartsWith($php." -d display_errors=stderr ".escapeshellarg($phar)." ", $manager->commands[0]);

			file_put_contents($bin, "");
			$manager->RunFolder($this->root."/tests");
			$this->assertStringStartsWith($php." -d display_errors=stderr ".escapeshellarg($bin)." ", $manager->commands[1]);
			$this->assertSame(">> $ phpunit .../models/ArticleTest.php", $manager->RunFunction($this->root."/tests/models/ArticleTest.php", "testSave", false)[0]);
		} finally {
			@unlink($bin);
			@unlink($phar);
		}
	}

	public function testExecuteKeepsStderr() {
		TestsHelper::Print("Testing Execute() returns stderr with stdout: PHP's messages go there, and the page shows them");
		$php = escapeshellarg(PHP_BINARY);
		$output = ExecutingTestsManager::Instance()->Run($php." -r ".escapeshellarg('echo "out\n"; fwrite(STDERR, "err\n");'));
		$this->assertContains("out", $output);
		$this->assertContains("err", $output);
	}

	public function testRunWithoutPhpUnitSaysSo() {
		TestsHelper::Print("Testing the run methods throw an explicit error without PHPUnit, and listing still works");
		$manager = CandidatesTestsManager::Instance()->Reset();
		$manager->AddTest([$this->root."/tests"], "app");
		$manager->candidates = [$this->root."/vendor/bin/phpunit", $this->root."/phpunit.phar"];
		foreach([
			fn() => $manager->RunFolder($this->root."/tests"),
			fn() => $manager->RunFile($this->root."/tests/models/ArticleTest.php"),
			fn() => $manager->RunFunction($this->root."/tests/models/ArticleTest.php", "testSave"),
			fn() => $manager->RunAllTests(),
		] as $run) {
			try {
				$run();
				$this->fail("expected MagratheaException");
			} catch(MagratheaException $ex) {
				$this->assertStringStartsWith("PHPUnit not found", $ex->getMessage());
				$this->assertStringContainsString("composer require --dev phpunit/phpunit", $ex->getMessage());
				$this->assertStringContainsString($this->root."/vendor/bin/phpunit", $ex->getMessage());
			}
		}
		$this->assertSame([], $manager->commands);
		$this->assertSame(["ArticleTest.php"], array_values($manager->GetTestsFromFolder($this->root."/tests/models")));
	}

	private const BOOTSTRAP = " --bootstrap ";

	// creates config files in the test's folder, and removes them after $fn (tearDown() doesn't know them)
	private function WithConfigs(array $names, \Closure $fn): void {
		$files = array_map(fn($name) => $this->root."/".$name, $names);
		foreach($files as $file) file_put_contents($file, "<phpunit/>");
		try {
			$fn(...$files);
		} finally {
			foreach($files as $file) @unlink($file);
		}
	}

	public function testCacheFlag() {
		TestsHelper::Print("Testing the runner doesn't pass --cache-result-file, which PHPUnit 11 refuses");
		$this->manager->AddTest([$this->root."/tests"], "app");
		$this->manager->RunFolder($this->root."/tests");
		$this->assertStringContainsString(" --do-not-cache-result ", $this->manager->commands[0]);
		$this->assertStringNotContainsString("--cache-result-file", $this->manager->commands[0]);
		$this->assertStringStartsWith("--cache-result-file=", $this->manager->GetCacheDestination(), "deprecated, stays until 4.0");
	}

	public function testConfigIsKeptOnlyWhenGiven() {
		TestsHelper::Print("Testing AddTest() keeps the config, and adds no key without one");
		$this->manager->AddTest(["/app/a"], "a", "/app/phpunit.xml")->AddTest(["/app/b"], "b", null);
		$this->assertSame([
			["name" => "a", "folders" => ["/app/a"], "config" => "/app/phpunit.xml"],
			["name" => "b", "folders" => ["/app/b"]],
		], $this->manager->GetTests());
	}

	public function testConfigReplacesTheBootstrap() {
		TestsHelper::Print("Testing every run method passes the suite's config, escaped, and no --bootstrap");
		$this->WithConfigs(["it's; a config.xml"], function($config) {
			$this->manager->AddTest([$this->root."/tests"], "app", $config);
			$file = $this->root."/tests/models/ArticleTest.php";
			$this->manager->RunFolder($this->root."/tests/models");
			$this->manager->RunFile($file);
			$this->manager->RunFunction($file, "testSave");
			$this->manager->RunAllTests();
			$this->assertCount(4, $this->manager->commands);
			foreach($this->manager->commands as $command) {
				$this->assertStringContainsString(" -c ".escapeshellarg(realpath($config))." ", $command);
				$this->assertStringNotContainsString(self::BOOTSTRAP, $command);
			}
		});
	}

	public function testWithoutConfigUsesTheFrameworkBootstrap() {
		TestsHelper::Print("Testing a suite without config runs with the framework's bootstrap");
		$this->manager->AddTest([$this->root."/tests"], "app");
		$this->manager->RunFolder($this->root."/tests");
		$this->assertStringContainsString(self::BOOTSTRAP.escapeshellarg(dirname(__DIR__)."/phpUnitBootstrap.php")." ", $this->manager->commands[0]);
		$this->assertStringNotContainsString(" -c ", $this->manager->commands[0]);
	}

	public function testMostSpecificFolderGivesTheConfig() {
		TestsHelper::Print("Testing the most specific registered folder gives the config, in any order");
		$this->WithConfigs(["all.xml", "models.xml"], function($all, $models) {
			$file = $this->root."/tests/models/ArticleTest.php";
			$entries = [[$this->root."/tests", $all], [$this->root."/tests/models", $models]];
			foreach([$entries, array_reverse($entries)] as $order) {
				$this->manager->Reset();
				foreach($order as [$folder, $config]) $this->manager->AddTest([$folder], null, $config);
				$this->manager->RunFolder($this->root."/tests");
				$this->manager->RunFolder($this->root."/tests/models");
				$this->manager->RunFile($file);
				$this->manager->RunFunction($file, "testSave");
				foreach([$all, $models, $models, $models] as $i => $config) {
					$this->assertStringContainsString(" -c ".escapeshellarg(realpath($config))." ", $this->manager->commands[$i]);
				}
			}

			// a more specific folder without a config runs without one
			$this->manager->Reset()->AddTest([$this->root."/tests"], "all", $all)->AddTest([$this->root."/tests/models"], "models");
			$this->manager->RunFile($file);
			$this->assertStringContainsString(self::BOOTSTRAP, $this->manager->commands[0]);

			// the same folder twice: the entry with a config counts, but "Run all" runs each entry as registered
			$this->manager->Reset()->AddTest([$this->root."/tests"], "plain")->AddTest([$this->root."/tests"], "all", $all);
			$this->manager->RunFile($file);
			$this->manager->RunAllTests();
			$this->assertStringContainsString(" -c ", $this->manager->commands[0]);
			$this->assertStringContainsString(self::BOOTSTRAP, $this->manager->commands[1]);
			$this->assertStringContainsString(" -c ", $this->manager->commands[2]);
		});
	}

	public function testMissingConfigThrowsOnlyWhenRunning() {
		TestsHelper::Print("Testing a missing config throws when running, before anything runs, and listing still works");
		$missing = $this->root."/missing.xml";
		$file = $this->root."/tests/models/ArticleTest.php";
		$this->manager->AddTest([$this->root."/outside"], "fine")->AddTest([$this->root."/tests"], "app", $missing);
		$message = "PHPUnit config not found: ".$missing;
		$this->assertInvalidPath(fn() => $this->manager->RunFolder($this->root."/tests"), $message);
		$this->assertInvalidPath(fn() => $this->manager->RunFile($file), $message);
		$this->assertInvalidPath(fn() => $this->manager->RunFunction($file, "testSave"), $message);
		$this->assertInvalidPath(fn() => $this->manager->RunAllTests(), $message);
		$this->assertSame(["ArticleTest.php"], array_values($this->manager->GetTestsFromFolder($this->root."/tests/models")));
		$this->assertSame(["testSave"], array_values($this->manager->GetMethodsFromTest($file)));
	}

	public function testPhpBinary() {
		TestsHelper::Print("Testing the runner uses PHP_BINDIR's php when it's executable, else the PATH's");
		$this->manager->AddTest([$this->root."/tests"], "app");
		$bin = $this->root."/php bin";
		mkdir($bin);
		try {
			$this->manager->phpBinDir = $bin;
			$this->manager->RunFolder($this->root."/tests");
			file_put_contents($bin."/php", "");
			chmod($bin."/php", 0644);
			$this->manager->RunFolder($this->root."/tests");
			chmod($bin."/php", 0755);
			$this->manager->RunFolder($this->root."/tests");
		} finally {
			@unlink($bin."/php");
			@rmdir($bin);
		}
		$this->assertStringStartsWith("'php' -d ", $this->manager->commands[0]);
		$this->assertStringStartsWith("'php' -d ", $this->manager->commands[1]);
		$this->assertStringStartsWith(escapeshellarg($bin."/php")." -d ", $this->manager->commands[2]);

		$this->manager->phpBinDir = null;
		$this->manager->RunFolder($this->root."/tests");
		$expected = is_executable(PHP_BINDIR."/php") ? PHP_BINDIR."/php" : "php";
		$this->assertStringStartsWith(escapeshellarg($expected)." -d ", $this->manager->commands[3]);
	}

	public function testExecuteKeepsTheExitCode() {
		TestsHelper::Print("Testing Execute() keeps the command's exit code");
		$manager = ExecutingTestsManager::Instance();
		$manager->Run(escapeshellarg(PHP_BINARY)." -r ".escapeshellarg("exit(2);"));
		$this->assertSame(2, $manager->GetExitCode());
		$manager->Run(escapeshellarg(PHP_BINARY)." -r ".escapeshellarg("exit(0);"));
		$this->assertSame(0, $manager->GetExitCode());
	}

	public function testExitCodeOfARun() {
		TestsHelper::Print("Testing GetExitCode() is the last run's: the highest one after RunAllTests(), null when nothing ran");
		$this->assertNull($this->manager->GetExitCode());
		$this->manager->AddTest([$this->root."/tests", $this->root."/tests/models"], "app")->AddTest([$this->root."/outside"], "out");
		$this->manager->exitCodes = [1, 0, 2, 0];
		$this->manager->RunFolder($this->root."/tests");
		$this->assertSame(1, $this->manager->GetExitCode());
		$this->manager->RunAllTests();
		$this->assertSame(2, $this->manager->GetExitCode(), "a later run that passes doesn't hide the failure");
		$this->manager->RunAllTests();
		$this->assertSame(0, $this->manager->GetExitCode());
		try {
			$this->manager->RunFolder("/etc");
			$this->fail("expected MagratheaException");
		} catch(MagratheaException $ex) {
			$this->assertNull($this->manager->GetExitCode(), "a refused run doesn't keep the previous code");
		}
		$this->manager->Reset()->RunAllTests();
		$this->assertNull($this->manager->GetExitCode());
	}

	// renders a Tests page view with $manager as the TestsManager
	private function Render(string $view, TestsManager $manager, array $post = []): string {
		$previous = TestsManager::Instance();
		TestsManager::MockClass($manager);
		$previousAdmin = AdminManager::Instance();
		AdminManager::MockClass(TestsPageAdminManager::Instance());
		$_POST = $post;
		ob_start();
		try {
			include(__DIR__."/../../Admin/views/".$view.".php");
		} finally {
			$output = ob_get_clean();
			$_POST = [];
			TestsManager::MockClass($previous);
			AdminManager::MockClass($previousAdmin);
		}
		return $output;
	}

	public function testRunActionShowsABadge() {
		TestsHelper::Print("Testing the run action shows pass/fail from the exit code, and runs everything");
		$this->manager->AddTest([$this->root."/tests"], "a")->AddTest([$this->root."/outside"], "b");
		$this->manager->exitCodes = [0, 1, 0];
		$output = $this->Render("actions/test-run", $this->manager, ["folder" => $this->root."/tests"]);
		$this->assertStringContainsString("bg-success", $output);
		$output = $this->Render("actions/test-run", $this->manager, ["all" => "1"]);
		$this->assertStringContainsString("bg-danger", $output);
		$this->assertStringContainsString("exit code 1", $output);
		$this->assertCount(3, $this->manager->commands);
		$output = $this->Render("actions/test-run", $this->manager->Reset(), ["all" => "1"]);
		$this->assertStringContainsString("nothing ran", $output);
	}

	public function testPageSaysWhenPhpUnitIsMissing() {
		TestsHelper::Print("Testing the Tests page shows GetPhpUnit()'s error, and no Codeception card");
		$manager = CandidatesTestsManager::Instance()->Reset();
		$manager->candidates = [$this->root."/<b>phpunit"];
		$output = $this->Render("pages/tests", $manager);
		$this->assertStringContainsString("PHPUnit not found", $output);
		$this->assertStringContainsString("&lt;b&gt;phpunit", $output);
		$this->assertStringContainsString("Run all", $output);
		$this->assertStringNotContainsString("Codeception", $output);

		$manager->candidates = [__FILE__];
		$this->assertStringNotContainsString("PHPUnit not found", $this->Render("pages/tests", $manager));
	}

	public function testPageListsEachFolderInItsOwnContainer() {
		TestsHelper::Print("Testing the Tests page gives each folder of a test its own list of files");
		$this->manager->AddTest([$this->root."/tests", $this->root."/outside"], "a")->AddTest([$this->root."/tests/models"], "b");
		$output = $this->Render("pages/tests", $this->manager);
		preg_match_all('/<div id="(files-folder-[^"]+)"/', $output, $ids);
		$this->assertSame(["files-folder-1-0", "files-folder-1-1", "files-folder-2-0"], $ids[1]);
		foreach($ids[1] as $i => $id) {
			$folder = $this->root.["/tests", "/outside", "/tests/models"][$i];
			$this->assertStringContainsString("viewFolder('".$folder."', 'test-results-".[1, 1, 2][$i]."', '#".$id."');", $output);
		}
	}

	public function testNothingIsAllowedWithoutRegisteredTests() {
		TestsHelper::Print("Testing nothing runs when no test folder is registered");
		$this->assertInvalidPath(fn() => $this->manager->RunFolder($this->root."/tests"));
	}

}
