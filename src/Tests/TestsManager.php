<?php

namespace Magrathea\Tests;

use function Magrathea\p_r;
use Magrathea\Exceptions\MagratheaException;

#######################################################################################
####
####    MAGRATHEA PHP
####    Magrathea by Paulo Henrique Martins
####    Platypus technology
####    Tests Manager created: 2023-03 by Paulo Martins
####
#######################################################################################

/**
 * Class for handling and code generations
 */
class TestsManager extends \Magrathea\Singleton { 

	/**
	 * tests format:
	 * [ "name", "folders", "config" (only when given to AddTest()) ]
	 */
	private $tests = [];
	private $phpunit;
	/** exit code of the last command: `Execute()` sets it */
	protected ?int $exitCode = null;

	public static function TestFolderPrint($path) {
		$folders = explode('/', $path);
		$lastTwo = array_slice($folders, -2);
		return implode('/', $lastTwo);
	}

	/**
	 * Where to look for PHPUnit, in order: the project's `vendor/bin/phpunit` (Composer's bin folder, next to
	 * the autoloader), then the framework's own `phpunit.phar`, which exists only in a checkout of the framework:
	 * the Composer package doesn't ship it.
	 * @return array<string> 	file paths
	 */
	protected function PhpUnitCandidates(): array {
		$candidates = [];
		if(class_exists(\Composer\Autoload\ClassLoader::class, false)) {
			$vendor = dirname((new \ReflectionClass(\Composer\Autoload\ClassLoader::class))->getFileName(), 2);
			$candidates[] = $vendor."/bin/phpunit";
		}
		$candidates[] = dirname(__DIR__, 2)."/phpunit.phar";
		return $candidates;
	}

	/**
	 * Gets the PHPUnit to run (see `PhpUnitCandidates()`). Only running tests needs it: listing them doesn't.
	 * @return string 		file path
	 * @throws MagratheaException 	when there's none, saying what to install
	 */
	public function GetPhpUnit(): string {
		$candidates = $this->PhpUnitCandidates();
		foreach($candidates as $file) {
			if(is_file($file)) return $file;
		}
		throw new MagratheaException("PHPUnit not found: the tests run with the project's vendor/bin/phpunit (composer require --dev phpunit/phpunit), or a phpunit.phar in a checkout of the framework. Looked for: ".implode(", ", $candidates));
	}

	/**
	 * PHP's binaries folder
	 * @return string 		folder path
	 */
	protected function PhpBinDir(): string {
		return PHP_BINDIR;
	}

	/**
	 * Gets the PHP that runs PHPUnit: the CLI installed with the PHP running now, or whatever `php` is in the PATH.
	 * Not `PHP_BINARY`: under a web server it can be empty, or php-fpm.
	 * @return string 		file path, or "php"
	 */
	private function GetPhpBinary(): string {
		$php = $this->PhpBinDir()."/php";
		return (is_file($php) && is_executable($php)) ? $php : "php";
	}

	/**
	 * Gets the command that runs PHPUnit: with the suite's own config, or else with the framework's bootstrap
	 * @param boolean 		$debug		should include debug param
	 * @param string|null 	$config		the suite's `phpunit.xml`
	 * @return string 		command, arguments escaped
	 * @throws MagratheaException 	PHPUnit or the config not found
	 */
	private function GetPhar($debug=false, ?string $config=null): string {
		// PHP's messages go to stderr (Execute() merges it into the output): on stdout, the first one (PHPUnit 10's
		// phar prints deprecations while it loads, on PHP 8.4+) counts as headers sent, and every later
		// http_response_code() in the tests fails and reads back false
		$pharCommand = escapeshellarg($this->GetPhpBinary())." -d display_errors=stderr ".escapeshellarg($this->GetPhpUnit());
		if($debug) {
			$pharCommand .= " --testdox";
		}
		if($config !== null) {
			// no --bootstrap: it would replace the config's own
			if(!is_file($config)) throw new MagratheaException("PHPUnit config not found: ".$config);
			$pharCommand .= " -c ".escapeshellarg(realpath($config));
		} else {
			$pharCommand .= " --bootstrap ".escapeshellarg(__DIR__."/phpUnitBootstrap.php");
		}
		$pharCommand .= $this->GetRunExtras();
		return $pharCommand;
	}

	/**
	 * Gets a `--cache-result-file` option. The runner doesn't use it: PHPUnit 11 refuses the option.
	 * @deprecated 3.0.4 	`GetRunExtras()` passes `--do-not-cache-result`, will be removed in 4.0
	 * @return string 		option, escaped
	 */
	public function GetCacheDestination(): string {
		$destination = realpath(__DIR__."/../../../cache/")."/.phpunit.result.cache";
		return "--cache-result-file=".escapeshellarg($destination);
	}

	/**
	 * Gets the options every run has
	 * @return string 		options, with a leading space
	 */
	public function GetRunExtras(): string {
		return " --display-deprecations --display-warnings --display-notices --display-errors --do-not-cache-result";
	}

	public function AddMagrathaTests() {
		$thisFolder = __DIR__;
		array_push($this->tests, [
			'name' => "Magrathea Tests",
			'folders' => [$thisFolder."/MagratheaTests"]
		], [
			'name' => "Magrathea Admin",
			'folders' => [$thisFolder."/MagratheaAdminTests"]
		]);
	}

	/**
	 * Add custom test
	 * @param 	array		$folders 	folders
	 * @param 	string 	$name			name (default: the first folder's name)
	 * @param 	string|null 	$config		path of the `phpunit.xml` these folders run with: its bootstrap and settings
	 * 									apply, instead of the framework's bootstrap. Checked when running, not here
	 * @return 	TestsManager  		itself
	 */
	public function AddTest(array $folders, $name=null, ?string $config=null): TestsManager {
		if(empty($name)) {
			$name = basename(rtrim($folders[0] ?? "", "/"));
		}
		$test = [
			'name' => $name,
			'folders' => $folders,
		];
		if($config !== null) $test['config'] = $config;
		$this->tests[] = $test;
		return $this;
	}

	/**
	 * Gets the array of tests
	 * @return 		array 		$tests
	 */
	public function GetTests(): array {
		return $this->tests;
	}

	/**
	 * Run all the tests: every folder of every registered test, in the order they were added, each with its own
	 * test's config. Paths and configs are checked before the first one runs.
	 * `GetExitCode()` is then the highest of the runs' exit codes: 0 only if all of them passed.
	 * @param 	boolean		$debug		is this a full debug? (TODO)
	 * @return 	array			response (every folder's response, one after the other)
	 * @throws 	MagratheaException	invalid test path, or PHPUnit or a config not found
	 */
	public function RunAllTests($debug=false): array {
		$this->exitCode = null;
		$commands = [];
		foreach($this->tests as $test) {
			foreach($test["folders"] as $folder) {
				$commands[] = $this->GetPhar($debug, $test["config"] ?? null)." ".escapeshellarg($this->GetTestFolder($folder));
			}
		}
		$response = [];
		$exitCode = null;
		foreach($commands as $command) {
			array_push($response, ">> $ ".$command, ...$this->Execute($command));
			if($this->exitCode !== null) $exitCode = max($exitCode ?? 0, $this->exitCode);
		}
		$this->exitCode = $exitCode;
		return $response;
	}

	/**
	 * Gets PHPUnit's exit code for the last `Run*()` call: 0 when the tests passed
	 * @return 	int|null		exit code; null if nothing ran (no call yet, no tests, or the call threw)
	 */
	public function GetExitCode(): ?int {
		return $this->exitCode;
	}

	/**
	 * Gets the real path of a path inside a registered test folder (or of the folder itself).
	 * Anything else (`../`, a symlink pointing out, a missing path) throws, so the admin's Tests page
	 * can't run or read files outside the test folders.
	 * @param 	string 		$path		path to check
	 * @return 	string		real path
	 * @throws 	MagratheaException	invalid test path
	 */
	private function GetPathInTestFolders($path): string {
		$realPath = (is_string($path) && $path !== "" && !str_contains($path, "\0")) ? realpath($path) : false;
		if($realPath) {
			foreach($this->tests as $test) {
				foreach($test["folders"] as $folder) {
					$root = realpath($folder);
					if(!$root) continue;
					if($realPath === $root || str_starts_with($realPath, rtrim($root, "/")."/")) return $realPath;
				}
			}
		}
		throw new MagratheaException("invalid test path");
	}
	/**
	 * Gets the config of the registered folder that contains a path: the most specific folder, if several do.
	 * If the same folder was registered more than once, the first entry with a config counts.
	 * @param 	string 		$realPath		real path, already checked (see `GetPathInTestFolders()`)
	 * @return 	string|null		config path, as given to `AddTest()`; null if the folder has none
	 */
	private function GetConfigFor(string $realPath): ?string {
		$config = null;
		$length = -1;
		foreach($this->tests as $test) {
			foreach($test["folders"] as $folder) {
				$root = realpath($folder);
				if(!$root) continue;
				if($realPath !== $root && !str_starts_with($realPath, rtrim($root, "/")."/")) continue;
				if(strlen($root) > $length || (strlen($root) === $length && $config === null)) {
					$length = strlen($root);
					$config = $test["config"] ?? null;
				}
			}
		}
		return $config;
	}
	/**
	 * Gets the real path of a registered test folder, or of a folder inside one
	 * @param 	string 		$folder		folder path
	 * @return 	string		real path
	 * @throws 	MagratheaException	invalid test path
	 */
	private function GetTestFolder($folder): string {
		$path = $this->GetPathInTestFolders($folder);
		if(!is_dir($path)) throw new MagratheaException("invalid test path");
		return $path;
	}
	/**
	 * Gets the real path of a test file: a `*Test.php` file inside a registered test folder
	 * @param 	string 		$file		file path
	 * @return 	string		real path
	 * @throws 	MagratheaException	invalid test path
	 */
	private function GetTestFile($file): string {
		$path = $this->GetPathInTestFolders($file);
		if(!is_file($path) || substr($path, -8) !== 'Test.php') throw new MagratheaException("invalid test path");
		return $path;
	}

	/**
	 * Runs a shell command, its stderr merged into the output (PHP's messages go there: see `GetPhar()`),
	 * and keeps its exit code for `GetExitCode()`
	 * @param 	string 		$command	command, arguments already escaped
	 * @return 	array			output lines, stdout and stderr
	 */
	protected function Execute(string $command): array {
		$output = [];
		exec($command." 2>&1", $output, $this->exitCode);
		return $output;
	}

	/**
	 * Run all the tests from a specific folder
	 * @param 	string 		$folder		full path of folder: a registered test folder, or a folder inside one
	 * @param 	boolean		$debug		is this a full debug? (TODO)
	 * @return 	array			response
	 * @throws 	MagratheaException	invalid test path, or PHPUnit or the config not found
	 */
	public function RunFolder($folder, $debug=false): array {
		$this->exitCode = null;
		$folder = $this->GetTestFolder($folder);
		$command = $this->GetPhar($debug, $this->GetConfigFor($folder))." ".escapeshellarg($folder);
		if($debug) {
//			$command .= " --debug";
		}
		return [">> $ ".$command, ...$this->Execute($command)];
	}

	/**
	 * Runs a specific test file
	 * @param 	string 		$file			full path of file: a `*Test.php` file inside a registered test folder
	 * @param 	boolean		$debug		is this a full debug? (TODO)
	 * @return 	array			response
	 * @throws 	MagratheaException	invalid test path, or PHPUnit or the config not found
	 */
	public function RunFile($file, $debug=true): array {
		$this->exitCode = null;
		$file = $this->GetTestFile($file);
		$command = $this->GetPhar($debug, $this->GetConfigFor($file))." ".escapeshellarg($file);
		return [">> $ ".$command, ...$this->Execute($command)];
	}

	/**
	 * Runs a specific test function from a file
	 * @param 	string 		$file			full path of file: a `*Test.php` file inside a registered test folder
	 * @param 	string 		$fn				full name of function (letters, digits and `_` only)
	 * @param 	boolean		$debug		is this a full debug? (TODO)
	 * @return 	array			response
	 * @throws 	MagratheaException	invalid test path or function name, or PHPUnit or the config not found
	 */
	public function RunFunction($file, $fn, $debug=true): array {
		$this->exitCode = null;
		$file = $this->GetTestFile($file);
		if(!is_string($fn) || !preg_match('/^\w+$/', $fn)) {
			throw new MagratheaException("invalid test function");
		}
		$command = $this->GetPhar($debug, $this->GetConfigFor($file));
		$command .= " --filter ".escapeshellarg($fn)." ".escapeshellarg($file);
		if ($debug) {
			$debugCommand = ">> $ ".$command;
		} else {
			$debugCommand = ">> $ ".basename($this->GetPhpUnit())." .../".self::TestFolderPrint($file);
		}
		return [$debugCommand, ...$this->Execute($command)];
	}

	/**
	 * Gets a folder and returns the available test files
	 * @param 	string 		$folder		a registered test folder, or a folder inside one
	 * @return 	array
	 * @throws 	MagratheaException	invalid test path
	 */
	public function GetTestsFromFolder($folder): array {
		$folder = $this->GetTestFolder($folder);
		$dirData = scandir($folder);
		$files = array();
		foreach ($dirData as $d) {
			if ($d === '.' or $d === '..') continue;
			array_push($files, $d);
		}
		$files = array_filter($files, function($file) {
			return substr($file, -8) === 'Test.php';
		});
		return $files;
	}
	/**
	 * Gets a file name and return the avaiable methods
	 * @param 		string  	$fileName		a `*Test.php` file inside a registered test folder
	 * @return 		array
	 * @throws 		MagratheaException	invalid test path
	 */
	public function GetMethodsFromTest($fileName): array {
		$exclude = ["setUp", "tearDown"];
		$contents = file_get_contents($this->GetTestFile($fileName));

		// Define the regular expression pattern
		$pattern = '/function\s+(\w+)\s*\(/';

		// Match the pattern against the contents of the file
		preg_match_all($pattern, $contents, $matches);
		$functions = array_diff($matches[1], $exclude);
		$functions = preg_grep('/^test/', $functions);

		// Return the array of function names
		return $functions;
	}



	public function RunTestSuite() {
		$file = __DIR__."/MagratheaTests/coreTest.php";

		$conf = $this->createConfiguration();
		$suiteBuilder = new \PHPUnit\TextUI\Configuration\TestSuiteBuilder();
		$suite = $suiteBuilder->build($conf);
		$suite->addTestFile($file);

		$cache = $this->getCache();

		$runner = new \PHPUnit\TextUI\TestRunner();
		$runner->run($conf, $cache, $suite);
	}

	private function createConfiguration () {
		$confBuilder = new \PHPUnit\TextUI\Configuration\Builder();
		$conf = $confBuilder->build($_SERVER['argv']);
		return $conf;
	}

	private function getCache() {
		$cache = new \PHPUnit\Runner\ResultCache\NullResultCache();
		return $cache;
	}

}
