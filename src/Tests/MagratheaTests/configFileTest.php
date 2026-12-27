<?php

use Magrathea\Tests\TestsHelper;
use Magrathea\ConfigFile;

class configFileTest extends \PHPUnit\Framework\TestCase {

	private $magConfig;
	private $configPath;
	private $fileName = "test_configFileTest.conf";

	protected function setUp(): void {
		parent::setUp();
		$dumpFolder = __DIR__."/test-dump";
		if (!file_exists($dumpFolder)) {
			mkdir($dumpFolder, 0777, true);
		}

		$this->configPath = realpath($dumpFolder);

		if( file_exists($this->configPath."/".$this->fileName))
			unlink($this->configPath."/".$this->fileName);
		$this->magConfig = new ConfigFile();
		$this->magConfig->setPath($this->configPath);
		$this->magConfig->setFile($this->fileName);
	}
	protected function tearDown(): void {
		if( file_exists($this->configPath."/".$this->fileName))
			unlink($this->configPath."/".$this->fileName);
		parent::tearDown();
	}		

	// Create a new Config
	function testCreateConfigFile(){
		TestsHelper::Print("testing magratheaConfig checking if we can create a config file...");
		$this->magConfig->Save();
		$this->assertTrue(file_exists($this->configPath."/".$this->fileName));
	}

	// Test Save a new Config with something
	function testSaveConfigFile(){
		TestsHelper::Print("testing magratheaConfig saving a config file...");
		$confs = array("config_test" => "ok", 
			"config_test2" => "another_ok" );
		$this->magConfig->setConfig($confs);
		$this->magConfig->Save(false);
		$this->assertTrue(file_exists($this->configPath."/".$this->fileName));
	}

	// if you save configs with sections and without sections in the same file, it shoulf be an error
	function testErrorWhenSavingAMixedArrayOfConfig(){
		TestsHelper::Print("testing magratheaConfig confirming an error when config file is invalid...");
		$confs = array(
			'this_section' => array(
				'this_var' => 'ok', 
				'this_other_var' => 'ok' ), 
			'simple_item' => 'ok'
		 );
		$this->magConfig->setConfig($confs);
//			$this->expectException(new PatternExpectation("/section/i"));
		$this->expectException(\Magrathea\Exceptions\MagratheaConfigException::class);
		$this->magConfig->Save(true);
	}

	// save a single item with section
	function testSaveASingleItemWithSections(){
		TestsHelper::Print("testing magratheaConfig saving a config file with sections...");
		$confs = array(
			'this_section' => array(
				'this_var' => 'ok' )
		 );
		$this->magConfig->setConfig($confs);
		$this->magConfig->Save(true);
		$this->assertTrue(file_exists($this->configPath."/".$this->fileName));
	}

	// Load a var from a config file
	function testLoadVarFromConfigFile(){
		TestsHelper::Print("testing magratheaConfig loading a var from a previously saved config file...");
		$confs = array('config_test' => "ok" );
		$this->magConfig->setConfig($confs);
		$this->magConfig->Save(false);

		$newConf = new ConfigFile();
		$newConf->setPath($this->configPath);
		$newConf->setFile($this->fileName);
		$var = $newConf->GetConfig("config_test");

		$this->assertEquals($var, "ok");
	}

	// Load a var from a section from a config file
	function testLoadVarFromSection(){
		TestsHelper::Print("testing magratheaConfig loading a var from a section...");
		$confs = array(
			'this_section' => array(
				'this_var' => 'ok', 
				'this_other_var' => 'ok2' ), 
			'this_other_section' => array(
				'this_var' => 'ok3', 
				'this_other_var' => 'ok4' ), 
			'this_last_section' => array() 
		 );
		$this->magConfig->setConfig($confs);
		$this->magConfig->Save(true);

		$newConf = new ConfigFile();
		$newConf->setPath($this->configPath);
		$newConf->setFile($this->fileName);
		$section = (array)$newConf->GetConfig();
		$this->assertCount(3, $section);

		$section = $newConf->GetConfig("this_section");
		$this->assertEquals($section["this_var"], "ok");

		$var = $newConf->getConfig("this_other_section/this_var");


		$this->assertEquals($var, "ok3");
	}


	function testIsStorable() {
		TestsHelper::Print("testing ConfigFile::IsStorable(): only what Save() writes and reads back the same...");
		foreach(["abc", "", "1", 3306, "p\$ss;#=word", "a'b", "https://x.com/?a=b&c", "Europe/Lisbon", " lead",
			"yes", "no", "true", "false", "0", "on", "off", "null", "C:\\dir\\", "\\\\server\\share",
			"a\"b", "\"", "end\"", "a\\\"b", "\${HOME}", "\\\${HOME}", "x\"\${HOME}\\"] as $value) {
			$this->assertTrue(ConfigFile::IsStorable($value), var_export($value, true));
		}
		foreach(["a\nb", "a\rb", "a\"\nb", null, ["x"], 1.5] as $value) {
			$this->assertFalse(ConfigFile::IsStorable($value), var_export($value, true));
		}
		// what IsStorable() accepts, Save() writes back exactly
		$values = ["a" => "p\$ss;#=word", "b" => "a'b", "c" => "1", "d" => "",
			"e" => "yes", "f" => "no", "g" => "true", "h" => "false", "i" => "0", "j" => "C:\\dir\\", "k" => "\\\\server\\share",
			"l" => "a\"b;c", "m" => "end\"", "n" => "\${HOME}", "o" => "x\"\\\${HOME}\\"];
		$this->magConfig->SetConfig(["s" => $values])->Save(true);
		$this->assertSame($values, $this->ReadBack()["s"]);
	}

	private function ReadBack(bool $sections = true): array {
		return parse_ini_file($this->configPath."/".$this->fileName, $sections);
	}
	// what the wizard and the admin do: a new ConfigFile loads the file and saves it
	private function LoadAndSave(bool $sections = true): void {
		$file = (new ConfigFile())->SetPath($this->configPath)->SetFile($this->fileName);
		$file->SetConfig($file->GetConfig())->Save($sections);
	}

	function testBooleansAndIntsReadBackAsStrings() {
		TestsHelper::Print("testing ConfigFile::Save() with PHP booleans and ints...");
		$values = ["t" => true, "f" => false, "port" => 3306, "zero" => 0, "one" => 1, "nothing" => null];
		$expected = ["t" => "1", "f" => "", "port" => "3306", "zero" => "0", "one" => "1", "nothing" => ""];
		$this->magConfig->SetConfig(["s" => $values])->Save(true);
		$this->assertSame($expected, $this->ReadBack()["s"]);
		$this->magConfig->SetConfig($values)->Save(false);
		$this->assertSame($expected, $this->ReadBack(false));
	}

	function testArraysKeepEveryItemAndKey() {
		TestsHelper::Print("testing ConfigFile::Save() keeps every array item (\"0\" and \"\" too) and its key...");
		$values = [
			"list" => ["a", "0", "", "false", "no", "true", "yes", "1", "b"],
			"sparse" => [2 => "two", 5 => "five"],
			"named" => ["host" => "h", "flag" => "false", "empty" => ""],
			"after" => "x",
		];
		$this->magConfig->SetConfig(["s" => $values])->Save(true);
		$this->assertSame($values, $this->ReadBack()["s"]);
		$this->LoadAndSave();
		$this->assertSame($values, $this->ReadBack()["s"]);
		$this->magConfig->SetConfig($values)->Save(false);
		$this->assertSame($values, $this->ReadBack(false));
		// booleans in an array follow the scalars' rule
		$this->magConfig->SetConfig(["s" => ["list" => [true, false, 0]]])->Save(true);
		$this->assertSame(["1", "", "0"], $this->ReadBack()["s"]["list"]);
	}

	function testSaveRefusesWhatTheParserCantReadBack() {
		TestsHelper::Print("testing ConfigFile::Save() refuses a \" right before a line break, and leaves the file as it was...");
		$path = $this->configPath."/".$this->fileName;
		foreach(["\"\n", "a\"\r\nb"] as $value) {
			foreach([$value, ["ok", $value]] as $entry) {
				file_put_contents($path, "[s]\n\tk = \"before\"\n");
				try {
					$this->magConfig->SetConfig(["s" => ["k" => $entry]])->Save();
					$this->fail("saved ".var_export($entry, true));
				} catch(\Magrathea\Exceptions\MagratheaConfigException $ex) {
					$this->assertStringContainsString("`k`", $ex->getMessage());
				}
				$this->assertSame(["s" => ["k" => "before"]], $this->ReadBack());
			}
		}
	}

	function testLoadAndSaveChangesNoValue() {
		TestsHelper::Print("testing a hand-written file reads back the same after ConfigFile loads and saves it, twice...");
		file_put_contents($this->configPath."/".$this->fileName, <<<'INI'
[general]
	use_environment = "dev"
[dev]
	q_false = "false"
	q_true = "true"
	q_yes = "yes"
	q_no = "no"
	q_zero = "0"
	q_one = "1"
	b_true = true
	b_false = false
	b_zero = 0
	empty =
	unc = '\\server\share'
	folder = 'C:\logs\'
	pass = 'se"cret'
	literal = '${HOME}'
	lines = "one
	two"
	list[] = "0"
	list[] = "no"
[production]
	simulate = "false"
INI);
		$before = $this->ReadBack();
		$this->assertSame("false", $before["dev"]["q_false"]);
		$this->assertSame(["1", "", "0", ""], [$before["dev"]["b_true"], $before["dev"]["b_false"], $before["dev"]["b_zero"], $before["dev"]["empty"]]);
		$this->LoadAndSave();
		$this->assertSame($before, $this->ReadBack());
		$this->LoadAndSave();
		$this->assertSame($before, $this->ReadBack(), "the second save");
	}

}



