# Config — Configuration Management

**File:** `src/Config.php`
**Namespace:** `Magrathea`
**Extends:** `Singleton`

Manages application configuration from an INI file. Sections are named by **environment**
(not by topic) and each environment section repeats its own full flat set of keys —
there is no section-inheritance or merging syntax.

---

## Configuration File Format

Place your config at:

```
<AppPath's parent>/configs/magrathea.conf
```

`MagratheaPHP::Load()` points `Config` at `MagratheaPHP::GetConfigRoot()`: the `configs`
folder (plural) one level **above** `AppPath()`. With `AppPath("/var/www/my-app/app")`, the
file is `/var/www/my-app/configs/magrathea.conf`.

`[general]` holds cross-environment settings, including `use_environment` (which section
is active by default when `SetEnvironment()` hasn't been called explicitly). It must name a
section that exists, or every `Get()` throws `MagratheaConfigException` ("Could not find
environment"). `MagratheaPHP`'s `Dev()`/`Prod()` don't change it: they only set the Debugger
mode. Every other section is a flat, self-contained environment — nothing is inherited or
merged between sections.

```ini
[general]
	use_environment = "dev"

[dev]
	db_host = "localhost"
	db_name = "my_db"
	db_user = "root"
	db_pass = "secret"
	db_port = "3306"
	timezone = "America/Sao_Paulo"
	jwt_key = "a-very-long-random-string-here-at-least-32-bytes-for-php-jwt-7"

[production]
	db_host = "db.prod.server"
	db_name = "my_db"
	db_user = "app_user"
	db_pass = "$=DB_PASSWORD"
	db_port = "3306"
	timezone = "America/Sao_Paulo"
	jwt_key = "$=JWT_SECRET"
```

### Keys the framework reads

All of them go in the environment sections (`[dev]`, `[production]`...); only `use_environment` goes in
`[general]`. Any other key is yours: read it with `Get()`.

| Key | Read by | Notes |
|-----|---------|-------|
| `db_host`, `db_name`, `db_user`, `db_pass` | `MagratheaPHP::Connect()` | All four, or none for a project without a database (`ProjectCheck` reports a half-filled set) |
| `db_port` | `MagratheaPHP::Connect()` | Optional: mysqli's default port without it |
| `timezone` | `MagratheaPHP::Load()`, `Connect()` | See [Timezone](#timezone) below |
| `db_sync_timezone` | `Connect()` | Optional; on by default when `timezone` is set |
| `logs_path` | `Logger` | Default `<magRoot>/logs` |
| `cache_path` | `MagratheaCache` | No default: caching fails without it |
| `no_cache` | `MagratheaCache` | `true` turns the response cache off; `false`, `0`, `no`, `off` or empty, quoted or not, keep it on |
| `backups_path` | `DB\Dump`, the admin's Dumps page, `db:dump`/`db:import` | Default `<magRoot>/backups` |
| `jwt_key` | `MagratheaApiControl::GetSecret()` | The JWT secret: use `$=ENV_VAR` in production |
| `app_url` | the admin's OpenApi feature | Scheme and host for Swagger's "try it out" requests |
| `bootstrap_unlocked` | the [Setup Wizard](../setup-wizard.md) | `true` opens the wizard on an existing install (still token-gated). Only in `[dev]`, if anywhere: `ProjectCheck` warns about it in any other environment |

`vendor/bin/magrathea check` (or the admin's Checks page) checks the config: the file parses,
`use_environment` names a section, the database keys, the timezone, and the folders exist and are
writable (see [ProjectCheck](project-check.md)).

### The `configs/` folder

Besides `magrathea.conf`, the framework keeps these files in `GetConfigRoot()`:

- `cors-origins.txt`: the API's allowed origins, read by `MagratheaApi::AllowFromFile()` and edited by
  the admin's CORS Origins feature;
- `.setup-token` and `.setup-locked`: the [Setup Wizard](../setup-wizard.md)'s token, and its lockout
  after ten wrong tries.

The folder holds the database password: it must not be reachable from the web.

### Timezone

`timezone` goes in each **environment** section (a copy in `[general]` is never read). It's a PHP
timezone identifier (`America/Sao_Paulo`, `UTC`...):

- `MagratheaPHP::Load()` passes it to `date_default_timezone_set()`, so `now()` and `date()` use it.
  Without it, PHP uses php.ini's default (often UTC). An invalid name is ignored the same way: PHP
  stays on its default.
- With it, `MagratheaPHP::Connect()` also syncs MySQL's session `time_zone` to PHP's on every
  connection, so `NOW()` and `CURRENT_TIMESTAMP` defaults agree with `now()`. Turn that off with
  `db_sync_timezone = false` in the same section (see the Database page).

`time_zone` (with an underscore) is **not** a config key: older samples and docs used it, and it was
always ignored. The admin's Server page and the Setup Wizard's Database step run a timezone check
(`TimezoneCheck`) that flags it, along with invalid names and PHP/MySQL clocks out of sync.

### Environment variable interpolation

Any value starting with `$=` is resolved via `getenv()` at read time, by both `GetConfig()`
and `GetConfigFromDefault()`:

```ini
db_pass = "$=DB_PASSWORD"
```

---

## Properties

| Property | Type | Default | Description |
|----------|------|---------|-------------|
| `$path` | `string` | `"configs"` | Config directory path |
| `$configFile` | `string` | `"magrathea.conf"` | Config file name |
| `$configs` | `array\|null` | `null` | Parsed config data (loaded once, then cached) |
| `$environment` | `string\|null` | `null` | Active environment name |

---

## Methods

### `SetPath(string $p): Config`
Override the default config directory.

```php
Config::Instance()->SetPath("/etc/myapp/config");
```

### `GetPath(): string`
Returns the current config path.

### `SetConfigFile(string $f): Config`
Change the config filename (default: `magrathea.conf`).

```php
Config::Instance()->SetConfigFile("app.conf");
```

### `GetConfigFile(): string`
Returns the config filename. Unlike `GetFilePath()`, it doesn't check that the file exists, so the
error page for a missing config uses it (with `GetPath()`) to say where it looked.

### `SetEnvironment(string $e): Config`
Sets the active environment for `Get()` / `GetConfigFromDefault()`. Does not itself read
or validate anything — the environment section is only looked up (and can throw) the next
time a default-scoped read happens.

```php
Config::Instance()->SetEnvironment("production");
```

### `GetEnvironment(): string`
Returns the active environment name. If none was set explicitly via `SetEnvironment()`,
it's resolved from `general/use_environment` in the config file.

### `GetAvailableEnvironments(): array`
Returns every top-level section name except `general`.

### `GetConfig(string $config_name = ""): array|string`
Reads from the **root** of the parsed config — not environment-scoped.
- Empty string (default): returns the entire parsed config.
- `"section"`: returns that whole section as an array.
- `"section/key"`: returns a single key from that section.

```php
$prodSection = Config::Instance()->GetConfig("production");
// ["db_host" => "db.prod.server", "db_name" => "my_db", ...]

$prodHost = Config::Instance()->GetConfig("production/db_host");
// "db.prod.server"
```

### `Get(string $config_name): string|int|null`
Alias for `GetConfigFromDefault($config_name)`. Reads a bare key from the **active
environment** section (see `GetEnvironment()`).

```php
$host = Config::Instance()->Get("db_host");
```

### `GetConfigFromDefault(string $config_name, bool $throwable = false): string|int|null`
Reads a bare key from the active environment section. Throws `MagratheaConfigException`
if the environment section itself is missing from the file. If the key is missing within
that section, returns `null` unless `$throwable` is `true`, in which case it throws
`MagratheaConfigException` (code `704`).

```php
$value = Config::Instance()->GetConfigFromDefault("jwt_key", true);
```

### `GetConfigSection(string $section_name): array`
Returns a named section as an array (any section — not necessarily the active
environment). Throws `MagratheaConfigException` if the section is empty/missing.
There is **no** merging with any other section.

```php
$db = Config::Instance()->GetConfigSection("production");
echo $db["db_host"];
```

### `SetConfig(array $c): Config`
Manually overrides the parsed config array (useful for testing — bypasses the file
entirely).

```php
Config::Instance()->SetConfig([
    "dev" => ["db_host" => "localhost", "db_name" => "test_db"],
]);
```

### `GetFilePath(): string`
Returns the full resolved path to the config file (`$path . "/" . $configFile`). Throws
`MagratheaConfigException` if the path is empty or the file doesn't exist.

---

## Usage Examples

### Read the active environment's config

```php
use Magrathea\Config;

$host = Config::Instance()->Get("db_host");
$user = Config::Instance()->Get("db_user");
```

### Read a specific environment regardless of which is active

```php
$prodHost = Config::Instance()->GetConfig("production/db_host");
// or the whole section:
$prod = Config::Instance()->GetConfigSection("production");
```

### Switch environment programmatically

```php
Config::Instance()->SetEnvironment("staging");
$host = Config::Instance()->Get("db_host"); // now reads [staging]
```

### Test with mock config

```php
Config::Instance()->SetConfig([
    "dev" => ["db_host" => "localhost", "db_name" => "test_db"],
]);
```

---

## ConfigFile — arbitrary INI files

**File:** `src/ConfigFile.php`
**Namespace:** `Magrathea`

A lower-level, non-singleton counterpart to `Config`: it reads/writes *any* INI file you
point it at (`SetPath()` + `SetFile()`), not just the app's `magrathea.conf`. The admin's
Configuration File page (through `Admin\ConfigEditor`, which saves only the keys a section already has:
see [the Admin](../admin/admin.md#the-configuration-file-page)) and the
[Setup Wizard](../setup-wizard.md)'s Configuration step use it.

```php
$fileControl = new \Magrathea\ConfigFile();
$fileControl->SetPath($dir)->SetFile("some.conf");
$data = $fileControl->GetConfig(); // whole file, or "section" / "section/key" like Config::GetConfig()
```

`Save()` writes every string quoted, as `key = "value"` (an empty one as `key = `), so text reads back as it
was: `"false"`, `"true"`, `"yes"`, `"no"` and `"0"` too (before 3.0.4 they became `""` or `"1"`). Arrays are written
as `key[] = "value"`, or `key[name] = "value"` when their keys aren't 0, 1, 2…, with every item kept. PHP's
`true` reads back as `"1"`, `false` and `null` as `""`, and an int as text (`3306` → `"3306"`).

Backslashes, `"` and `${` are escaped, so `se"cret` and a literal `${HOME}` read back as written. To read an
environment variable, use `$=NAME`: a `"${NAME}"` written by hand is expanded by PHP when the file is loaded, so a
save writes the variable's **value** in its place.

`ConfigFile::IsStorable($value)` tells whether a value is text on one line (or an int): the Setup Wizard and the
admin's Configuration File page refuse the ones you type that aren't. A multi-line value already in the file is
kept, except one with a `"` right before a line break, which the INI parser can't read back: `Save()` throws
`MagratheaConfigException`, naming the key, and doesn't touch the file. `Save()` rewrites the whole file: comments
are lost.

#### Flags are text

An unquoted `false` in the file reads as `""`, but a quoted `"false"` (what `Save()` writes for that text) is a
non-empty string, which a plain `if` takes for **true**. Read a flag with `filter_var()`:

```php
$simulate = filter_var(Config::Instance()->Get("simulate"), FILTER_VALIDATE_BOOLEAN);
```

The framework's own flags (`no_cache`, `db_sync_timezone`, `bootstrap_unlocked`) all take `false`, `0`, `no`, `off`
and an empty value, quoted or not, as off.

`GetConfig()` throws `MagratheaConfigException` both when the file is missing and when it
exists but fails to parse as valid INI (`parse_ini_file()` returning `false`) — the same
exception type either way, so callers can't distinguish the two failure modes from the
exception alone. An empty-but-valid file is not an error: it parses to `[]` and `GetConfig()`
returns that empty array. `GetConfigSection($name)` has its own, separate re-parse of the
file and does not benefit from this check — a malformed file there is indistinguishable
from an empty one: both silently return `null` (its own `!$configSection` throw branch is
unreachable, since the preceding `empty($configSection)` check already returns `null` for
both cases).

---

## Integration with MagratheaPHP

`MagratheaPHP::Load()` calls `Config::Instance()->SetPath(GetConfigRoot())`, then reads `timezone`,
which parses the file (a missing or broken file shows the error page and stops), and sets PHP's
timezone. You don't normally need to call `Config` directly during bootstrap. The Setup Wizard reads
`configs/magrathea.conf` itself and never calls `Load()`: it works without the file.

---

## Notes

- The config file is only parsed once per request (cached in `$configs`).
- `GetConfig()` is **not** environment-scoped; `Get()` / `GetConfigFromDefault()` are.
  These are not interchangeable — pick based on whether you want the active environment
  or a specific named section.
- There is no section-inheritance syntax (`[section:env]` or similar) and no automatic
  merging between sections — each environment section repeats its full flat key set.
- Never hardcode credentials. Use `$=ENV_VAR_NAME` for secrets.
