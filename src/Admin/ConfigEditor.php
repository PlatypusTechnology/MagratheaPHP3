<?php

namespace Magrathea\Admin;

use Magrathea\Config;
use Magrathea\ConfigFile;
use Magrathea\Exceptions\MagratheaConfigException;

#######################################################################################
####
####    MAGRATHEA PHP
####    Magrathea by Paulo Henrique Martins
####    Platypus technology
####    ConfigEditor created: 2026-12 by Paulo Martins
####
#######################################################################################

/**
* The admin's Configuration File page (`?magrathea_page=config`), as arrays: the sections of `magrathea.conf`, the
* fields the page shows for one, and its save. A save writes only the keys the section already has: it never adds a
* key or a section, and the form's own fields (`RESERVED`: the CSRF token, the action, the submit button, the
* environment) are never written. Reserved names already in the file (written by 2.3.0 to 3.0.1) aren't shown, and any
* save drops them from every section, so one save from the page cleans the file. A save that would change a value or
* break the file is refused, and nothing is written. The view only renders.
*/
class ConfigEditor {

	/** the form's own fields: never shown as config keys, never saved */
	const RESERVED = ["magrathea_csrf_token", "magrathea-action", "magrathea-submit", "magrathea_use_environment"];

	/** why a changed value is refused (the Setup Wizard's words, see `ConfigFile::IsStorable()`) */
	const NOT_STORABLE = 'can\'t be stored as written: no line breaks';

	private ConfigFile $file;

	/**
	* @param 	ConfigFile|null 	$file 		the file to edit (default: the one `Config` reads, its `GetPath()` and `GetConfigFile()`)
	*/
	public function __construct(?ConfigFile $file = null) {
		if(!$file) {
			$config = Config::Instance();
			$file = (new ConfigFile())->SetPath($config->GetPath())->SetFile($config->GetConfigFile());
		}
		$this->file = $file;
	}

	/**
	* Is this name one of the form's own fields (`RESERVED`)?
	* @param 	mixed 	$key 	a key
	* @return 	bool
	*/
	public static function IsReserved($key): bool {
		return in_array($key, self::RESERVED, true);
	}

	/**
	* The whole file, as `ConfigFile::GetConfig()` parses it
	* @return 	array 	[section => [key => value]]
	* @throws 	MagratheaConfigException 	the file is missing or can't be parsed
	*/
	public function GetConfig(): array {
		return $this->file->GetConfig();
	}

	/**
	* Is `$section` a section of the file (`[general]` included)?
	* @param 	mixed 	$section 	section name
	* @return 	bool
	*/
	public function HasSection($section): bool {
		if(!is_string($section) || $section === "") return false;
		$config = $this->GetConfig();
		return array_key_exists($section, $config) && is_array($config[$section]);
	}

	/**
	* The fields the page shows for a section: its keys and values, without the reserved names
	* @param 	string 	$section 	section name
	* @return 	array 	[key => value]
	* @throws 	MagratheaConfigException 	the section isn't in the file
	*/
	public function Fields(string $section): array {
		$this->RefuseUnknownSection($section);
		return array_filter($this->GetConfig()[$section], fn($key) => !self::IsReserved($key), ARRAY_FILTER_USE_KEY);
	}

	/**
	* Saves a section from the posted form and writes the file (`ConfigFile::Save()`). Only the keys the section already
	* has are saved: a posted value replaces the key's value, as text, exactly as typed; a key that wasn't posted as a
	* string (or whose name PHP changed: `a.b` arrives as `a_b`), or that has several values (`key[] = …`), keeps its value, and any other posted key is ignored. Reserved names are never
	* written: the ones already in the file are dropped from every section. Other keys of other sections are written back
	* as they are; no section is ever removed.
	* Refused, with nothing written: a changed value that `ConfigFile::IsStorable()` rejects (`NOT_STORABLE`), and any
	* value in the file that `ConfigFile::Save()` can't write (a `"` right before a line break). The messages name the
	* keys, never their values.
	* @param 	mixed 	$section 	section name (the form's `magrathea_use_environment`)
	* @param 	array 	$posted 	the posted form (`$_POST`)
	* @return 	array 	["file" => file name, "section" => section name, "values" => the section as saved [key => value],
	* 					"changed" => the keys whose value changed, "cleaned" => the reserved names dropped [section => [names]]]
	* @throws 	MagratheaConfigException 	the section isn't in the file, a value is refused, or the file can't be written
	*/
	public function Save($section, array $posted): array {
		$this->RefuseUnknownSection($section);
		$config = [];
		$cleaned = [];
		foreach($this->GetConfig() as $name => $values) {
			if(!is_array($values)) {
				$config[$name] = $values;
				continue;
			}
			$config[$name] = $this->Fields($name);
			$dropped = array_values(array_intersect(array_map("strval", array_keys($values)), self::RESERVED));
			if($dropped) $cleaned[$name] = $dropped;
		}
		$saved = [];
		$changed = [];
		foreach($config[$section] as $key => $value) {
			$saved[$key] = (!is_array($value) && array_key_exists($key, $posted) && is_string($posted[$key])) ? $posted[$key] : $value;
			if($saved[$key] !== $value) $changed[] = $key;
		}
		$refused = array_filter($changed, fn($key) => !ConfigFile::IsStorable($saved[$key]));
		if($refused) {
			throw new MagratheaConfigException("Not saved: ".implode(", ", $refused)." ".self::NOT_STORABLE.".");
		}
		$config[$section] = $saved;
		$this->file->SetConfig($config);
		$this->file->Save(true);
		return [
			"file" => basename($this->file->GetPath()),
			"section" => $section,
			"values" => $saved,
			"changed" => $changed,
			"cleaned" => $cleaned,
		];
	}

	/**
	* @throws 	MagratheaConfigException 	the section isn't in the file
	*/
	private function RefuseUnknownSection($section): void {
		if($this->HasSection($section)) return;
		$name = is_string($section) ? $section : "";
		if($name === "") throw new MagratheaConfigException("No environment given");
		throw new MagratheaConfigException("Environment [".$name."] isn't in ".basename($this->file->GetPath()));
	}

}
