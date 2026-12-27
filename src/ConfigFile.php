<?php

namespace Magrathea;

use Magrathea\Admin\Admin;
use Magrathea\Admin\AdminManager;
use Magrathea\Errors\ErrorManager;
use Magrathea\Exceptions\MagratheaConfigException;

/**
* Magrathea Config loads and saves information in config files.
* 
*/
class ConfigFile { 
	private $path = __DIR__;
	private $configFileName = "magrathea.conf";
	private $configs = null;

	public function __construct(){
		$this->configs = null;
	}

	/**
	*	Set the path to the confi file
	*	@param 	string 	$p 		Path to be set
	*	@return 	ConfigFile
	*/
	public function SetPath($p){
		$this->path = rtrim($p, '/').'/';
		return $this;
	}
	/**
	 * gets config file path
	 * @return string 		full path
	 */
	public function GetPath(): string {

		return $this->path.$this->configFileName;
	}
	/**
	*	Sets the config information
	*	@param 	array 	$c 		Config to be set
	*	@return 	ConfigFile
	*/
	public function SetConfig($c){
		$this->configs = $c;
		return $this;
	}
	/**
	*	Sets the name of the config file
	*	@param 	string 	$filePath 	Name of the config file
	*	@return 	ConfigFile
	*/
	public function SetFile($filePath){
		$this->configFileName = $filePath;
		return $this;
	}
	/**
	*	Loads the configuration file
	*/
	private function LoadFile(){
		if(!file_exists($this->GetPath())){
			throw new MagratheaConfigException("Config file could not be found - ".$this->GetPath());
		}
	}
	/**
	*	Creates the configuration file if it doesn't exists. And saves it.
	*	@return 	boolean	 	True if the file exists; Return of `Save()` function if it doesn't
	*/
	public function CreateFileIfNotExists(){
		$file = $this->GetPath();
		if(!file_exists($file)){
			$create = @file_put_contents($file, '');
			if(!$create) {
				$error = error_get_last();
				ErrorManager::Instance()->DisplayMesage($error["message"]);
				return false;
			}
			return true;
		} else return true;
	}
	/**
	*	Gets configuration
	*	@param 	string 	$config_name 	Configuration to be got. If empty, returns all the configuration into the file
	*									If an acceptable config name, returns its value
	*	@return 	string|int|array	If `$config_name` is empty, returns all the configuration. Otherwise,
	*   @todo 	exception 704 on key does not exists
	*	@throws 	MagratheaConfigException	if the config file exists but could not be parsed
	*/
	public function GetConfig($config_name="") {
		if( is_null($this->configs) ){
			$this->loadFile();
			$this->configs = @parse_ini_file($this->GetPath(), true);
			if( $this->configs === false ){
				throw new MagratheaConfigException("There was an error trying to parse the config file - ".$this->GetPath());
			}
		}
		if( empty($config_name) ){
			return $this->configs;
		} else {
			$c_split = explode("/", $config_name);
			return ( count($c_split) == 1 ? @$this->configs[$config_name] : @$this->configs[$c_split[0]][$c_split[1]] );
		}
	}
	/**
	*	Gets a full config section
	*
	*	@param 	string 	$section_name 	Name of the section to be shown
	*
	*	@return 	array	 	All the values of the given section
	*   @todo 	exception 704 on key does not exists
	*/
	public function GetConfigSection($section_name){
		$this->loadFile();
		$configSection = @parse_ini_file($this->GetPath(), true);
		if( empty($configSection ) ) return null;
		if( !$configSection ){
			throw new MagratheaConfigException("There was an error trying to load the config file. No section [".$configSection."]<br/>");
		}
		return $configSection[$section_name];
	}

	/**
	*	Sets the correct format for the value: a string is always quoted, so it reads back as it is (`"false"` too).
	*	Backslashes, `"` and `${` are escaped, or the INI parser would drop one, end the value or expand it.
	*	PHP's `true` reads back as "1"; `false`, `null` and "" as "".
	*	@param 		mixed 		$value 		value to be saved
	*	@return 	string 		formatted value to be saved on config file
	*/
	private static function SaveValueOnConfig($value): string {
		if ($value === true) return "true";
		$value = (string)$value;
		if ($value === "") return "";
		return "\"".strtr($value, ["\\" => "\\\\", "\"" => "\\\"", "\${" => "\\\${"])."\"";
	}

	/**
	*	The line(s) for a key: one, or one for each item of an array (`key[] = …`, or `key[name] = …` when the keys
	*	aren't 0, 1, 2…)
	*	@param 		string|int 	$key 		key
	*	@param 		mixed 		$value 		value, or array of values
	*	@param 		string 		$indent 	what each line starts with
	*	@return 	string
	*	@throws 	MagratheaConfigException	a value has a `"` right before a line break: even escaped, the parser ends the value there
	*/
	private static function ConfigLines($key, $value, string $indent = ""): string {
		foreach ((array)$value as $item) {
			if (is_string($item) && preg_match('/"[\r\n]/', $item)) {
				throw new MagratheaConfigException("Not saved: `".$key."` has a `\"` right before a line break, which a config file can't hold. Change it by hand.");
			}
		}
		if (!is_array($value)) return $indent.$key." = ".self::SaveValueOnConfig($value)."\n";
		$lines = "";
		$isList = array_is_list($value);
		foreach ($value as $itemKey => $item) {
			$lines .= $indent.$key."[".($isList ? "" : $itemKey)."] = ".self::SaveValueOnConfig($item)."\n";
		}
		return $lines;
	}

	/**
	*	Can this value go in a config file and read back exactly as it is? Any text on one line can: `"` and a literal
	*	`${…}` (never expanded: use `$=NAME` for an environment variable), and `yes`, `no`, `true`, `false` and `0`. Those
	*	read back as text: `"false"` is truthy in PHP, so read a flag with `filter_var($value, FILTER_VALIDATE_BOOLEAN)`.
	*	Text with a line break isn't storable, nor is what isn't text or an int (null, arrays, floats, booleans).
	*	@param 		mixed 		$value 		the value
	*	@return 	bool
	*/
	public static function IsStorable($value): bool {
		if (is_int($value)) $value = (string)$value;
		if (!is_string($value)) return false;
		if (preg_match('/[\r\n]/', $value)) return false;
		if ($value === "") return true;
		$read = @parse_ini_string("value = ".self::SaveValueOnConfig($value));
		return is_array($read) && ($read["value"] ?? null) === $value;
	}

	/**
	*	Saves the config file. Strings read back as they are; PHP's `true` as "1", `false` and `null` as "", ints as text.
	*	Rewrites the whole file: comments in it are lost.
	*	@param 		boolean 	$save_sections 		A flag indicating if the sections should be saved also.
	*												Default: `true`
	*	@return 	boolean	 	True if the saved succesfully. False if got any error in the process
	*	@throws 	MagratheaConfigException	a value can't be written (a `"` right before a line break): the file isn't touched
	*/
	public function Save($save_sections=true) { 
		$content = "// generated by Magrathea at ".@date("Y-m-d h:i:s")."\n";
		$data = $this->configs;
		if( $data == null ) $data = array();
		if ($save_sections) { 
			foreach ($data as $key=>$elem) { 
				$content .= "\n[".$key."]\n"; 
				if(!is_array($elem)){
					throw new MagratheaConfigException("Hey, you! If you are gonna save a config file with sections, all the configs must be inside one section...", 1);
					
				}
				foreach ($elem as $key2=>$elem2) { 
					$content .= self::ConfigLines($key2, $elem2, "\t");
				}
			}
		} else {
			foreach ($data as $key=>$elem) { 
				$content .= self::ConfigLines($key, $elem);
			} 
		} 
		if(!is_writable($this->path)){
			throw new MagratheaConfigException("Permission denied on path: ".$this->path);
		}
		$file = $this->GetPath();
		if(file_exists($file)){
			@unlink($file);
		}
		if (!$handle = fopen($file, 'w')) { 
			throw new MagratheaConfigException("Oh noes! Could not open File: ".$file);
		} 
		if (!fwrite($handle, $content)) { 
			throw new MagratheaConfigException("Oh noes! Could not save File: ".$file);
		} 
		fclose($handle);
		return true;
	}	
}

?>