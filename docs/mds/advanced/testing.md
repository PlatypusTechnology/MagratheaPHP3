# Testing with MagratheaPHP

**Directory:** `src/Tests/`
**Namespace:** `Magrathea\Tests`

The framework ships with built-in test utilities to help you write unit tests for your models, APIs, and controllers.

---

## Test Infrastructure Files

| File | Description |
|------|-------------|
| `src/Tests/TestsManager.php` | Runs PHPUnit test folders/files from the admin's "Tests" page |
| `src/Tests/TestsHelper.php` | Two tiny helpers: `Debug()` (sets the Debugger to `NONE`) and `Print()` (a no-op) |
| `src/Tests/phpUnitBootstrap.php` | PHPUnit bootstrap: loads Composer's autoloader and sets the Debugger to `NONE` |

---

## PHPUnit Bootstrap

`phpUnitBootstrap.php` sets `error_reporting(E_ALL)`, requires `vendor/autoload.php` (it works both in a
framework checkout and installed under `vendor/`) and sets the Debugger to `NONE`, because DEV prints every
`MagratheaException` when it's created, caught ones included. It doesn't load any config or connect to a
database. Use it, or your own bootstrap, in `phpunit.xml`:

```xml
<!-- phpunit.xml -->
<phpunit bootstrap="vendor/platypustechnology/magratheaphp/src/Tests/phpUnitBootstrap.php">
    <testsuites>
        <testsuite name="Application">
            <directory>tests/</directory>
        </testsuite>
    </testsuites>
</phpunit>
```

---

## Mocking the Database

For unit tests that shouldn't hit a real database, call `Mock()` on the instance:

```php
use Magrathea\DB\Database;

class ProductControlTest extends \PHPUnit\Framework\TestCase {

    protected function setUp(): void {
        Database::Instance()->Mock(); // Database::Instance() is now a DatabaseSimulate
    }
}
```

`Mock()` replaces the `Database` singleton with `DatabaseSimulate` for the rest of the PHP process (there's
no un-mock; code that kept the old instance in a variable keeps using it). The simulator never connects:
- every query is recorded with `Debugger::AddQuery()`;
- `QueryAll()`/`QueryRow()` return `[]`, `QueryOne()` and `Query()` return `null`;
- `PrepareAndExecute()` returns `42`, so a model's `Insert()` gets `42` as its id;
- `Escape()` escapes without a connection, so the query builder works;
- `Transaction()` follows the real rules and records `START TRANSACTION`/`COMMIT`/`ROLLBACK`.

It can't return rows: anything that needs data back needs a real test database.

For integration tests, point the connection at a test database. It opens on the first query and stays open
for the rest of the process (one connection per `Database` instance):

```php
protected function setUp(): void {
    Database::Instance()->SetConnection("localhost", "test_db", "root", "");
}
```

---

## Mocking Configuration

`SetConfig()` replaces the whole parsed config. Give it the same shape as `magrathea.conf`: a
`[general]` section plus one flat section per environment.

```php
use Magrathea\Config;

Config::Instance()->SetConfig([
    "general" => ["use_environment" => "test"],
    "test"    => ["db_host" => "localhost", "db_name" => "test_db", "jwt_key" => "a-test-only-secret-of-32-bytes-or-more"],
])->SetEnvironment("test");

Config::Instance()->Get("db_name"); // "test_db"
```

---

## Mocking ConfigApp (Database-stored Config)

```php
use Magrathea\ConfigApp;

ConfigApp::Instance()->Mock([
    "feature_flag_x" => "true",
    "max_retries"    => "3",
]);

// Use it
$flag = ConfigApp::Instance()->GetBool("feature_flag_x"); // true

// Restore
ConfigApp::Instance()->UnMock();
```

---

## Testing Models

```php
use App\Models\Product;
use PHPUnit\Framework\TestCase;

class ProductModelTest extends TestCase {

    public function testFieldAssignment(): void {
        $product = new Product();
        $product->name  = "Widget";
        $product->price = 9.99;

        $this->assertEquals("Widget", $product->name);
        $this->assertEquals(9.99, $product->price);
    }

    public function testToArray(): void {
        $product = new Product();
        $product->name  = "Widget";
        $product->price = 9.99;

        $arr = $product->ToArray();
        $this->assertArrayHasKey("name", $arr);
        $this->assertEquals("Widget", $arr["name"]);
    }

    public function testIsEmpty(): void {
        $product = new Product();
        $this->assertTrue($product->IsEmpty());

        $product->SetPK(1);
        $this->assertFalse($product->IsEmpty());
    }
}
```

---

## Testing API Controllers

```php
use App\Api\ProductApiControl;
use PHPUnit\Framework\TestCase;

class ProductApiControlTest extends TestCase {

    private ProductApiControl $ctrl;

    protected function setUp(): void {
        // Mock the database before tests
        \Magrathea\DB\Database::Instance()->Mock();
        $this->ctrl = new ProductApiControl();
    }

    public function testListReturnsArray(): void {
        $result = $this->ctrl->List();
        $this->assertIsArray($result);
    }
}
```

### Calling an endpoint in raw mode

To test routing, authorization and error handling too, register the routes on a `MagratheaApi` in raw mode
and call `ExecuteUrl()`. It returns the response array instead of printing JSON:

```php
public function testListRoute(): void {
    \Magrathea\DB\Database::Instance()->Mock();
    $api = (new MagratheaApi())->SetRaw();
    $api->Add("GET", "products", new ProductApiControl(), "List");

    $rs = $api->ExecuteUrl("products", "GET");
    $this->assertTrue($rs["success"]);
    $this->assertEquals([], $rs["data"]); // the simulator returns no rows
}
```

An unknown route reads `$_SERVER["REQUEST_METHOD"]`, so set it in the test before checking for the 404.

- Raw mode bypasses the response cache: a cached action always runs and returns its data (2.4.0+).
- A protected route whose auth method returns `false` returns the 401 error array and never runs the
  action (2.4.0+), so authenticate first in tests of protected endpoints.

---

## Testing the Query Builder

The query builder doesn't execute SQL, it builds strings. String values are escaped through
`Database::Instance()->Escape()`, which opens a connection, so mock the database first (the simulator
escapes without one):

```php
use Magrathea\DB\Query;
use PHPUnit\Framework\TestCase;

class QueryBuilderTest extends TestCase {

    protected function setUp(): void {
        \Magrathea\DB\Database::Instance()->Mock();
    }

    public function testBasicSelect(): void {
        $sql = Query::Select()
            ->Table("products")
            ->Where("active = 1")
            ->Order("name ASC")
            ->Limit(10)
            ->SQL();

        $this->assertStringContainsString("FROM products", $sql);
        $this->assertStringContainsString("WHERE active = 1", $sql);
        $this->assertStringContainsString("ORDER BY name ASC", $sql);
        $this->assertStringContainsString("LIMIT 10", $sql);
    }

    public function testInsert(): void {
        $sql = Query::Insert()
            ->Table("products")
            ->Values(["name" => "Widget", "price" => 9.99])
            ->SQL();

        $this->assertStringContainsString("INSERT INTO products", $sql);
        $this->assertStringContainsString("Widget", $sql);
    }
}
```

---

## Simulating Email

```php
use Magrathea\MagratheaMail;
use PHPUnit\Framework\TestCase;

class MailTest extends TestCase {

    public function testEmailNotSentInTest(): void {
        $mail = new MagratheaMail();
        $mail->Simulate(); // don't actually send

        $mail->SetTo("test@example.com")
             ->SetFrom("noreply@app.com")
             ->SetSubject("Test")
             ->SetHTMLMessage("<p>Hello</p>");

        $result = $mail->Send();
        $this->assertTrue($result); // simulate always returns true
    }
}
```

---

## TestsManager (the admin's Tests page)

`TestsManager` is a singleton behind the admin's "Tests" page: it lists test folders, their `*Test.php` files
and their `test*` methods, and runs them by shelling out to PHPUnit, with the suite's own `phpunit.xml` or with
`phpUnitBootstrap.php`. It's not an assertion library, and it doesn't run anything by itself.

**Which PHPUnit** (`GetPhpUnit()`): the project's `vendor/bin/phpunit` (`composer require --dev phpunit/phpunit`,
10.5 or later: the runner passes its `--display-*` options), else the `phpunit.phar` at the root of a framework
checkout. The Composer package doesn't ship the phar (since 3.0). With neither, running a test throws
`MagratheaException("PHPUnit not found: …")`, which the Tests page shows; listing tests still works.

**Which bootstrap.** By default a suite runs with the framework's `phpUnitBootstrap.php`, which knows nothing
about your app: tests that need your autoloader, config or database fail with "Class not found" or similar. Pass
your `phpunit.xml` as `AddTest()`'s third argument (3.0.4+) and the suite runs with `-c <config>` and no
`--bootstrap`, so the config's bootstrap and settings apply. The config must name a bootstrap: without one,
PHPUnit loads none.

**The command** is `<php> -d display_errors=stderr <phpunit> (-c <config> | --bootstrap phpUnitBootstrap.php) …`,
where `<php>` is `PHP_BINDIR."/php"` if it's executable, else the `php` in the PATH (3.0.4+; it was always the
latter, which on shared hosting can be another version). It passes `--do-not-cache-result`, so runs from the page
leave no result cache. The output lines it returns are stdout and stderr together (`2>&1`), so PHP's messages
still show on the page. They don't go to stdout because, in the CLI, the first byte there counts as headers sent: one deprecation
printed early (PHPUnit 10's phar on PHP 8.4+ prints several while it loads) makes every later
`http_response_code()` in the tests fail and read back `false`. Run your own suite with the same flag.

```php
use Magrathea\Tests\TestsManager;

// e.g. in your Admin subclass, so the folder shows up on the Tests page
TestsManager::Instance()->AddTest([__DIR__ . "/../tests"], "App tests", __DIR__ . "/../phpunit.xml");

// the same calls the Tests page makes
$output = TestsManager::Instance()->RunAllTests();                                  // every registered folder
$output = TestsManager::Instance()->RunFolder(__DIR__ . "/../tests");             // array of output lines
$output = TestsManager::Instance()->RunFile(__DIR__ . "/../tests/OrderTest.php");
$output = TestsManager::Instance()->RunFunction(__DIR__ . "/../tests/OrderTest.php", "testTotal");
$passed = TestsManager::Instance()->GetExitCode() === 0;                          // of the last call
```

- `AddTest(array $folders, $name = null, ?string $config = null)`: without `$name`, the test is named after its first folder
  (`"/app/tests/models"` → `"models"`). Before 2.4.0 it read an undefined variable and got an empty name.
  `$config` applies to every run method. `RunFolder()`, `RunFile()` and `RunFunction()` use the config of the
  registered folder that contains the path, the most specific one if several do (if that one has no config, none is
  used). If the same folder is registered twice, the entry with a config wins. A config that doesn't exist
  throws `MagratheaException("PHPUnit config not found: …")` when running; listing tests still works.
- `RunAllTests()` runs every folder of every registered test, in the order they were added, and returns all
  their output lines (`RunFolder()`'s, one folder after the other). Before 2.4.0 it did nothing. Every path and config is checked before the first
  folder runs. It's the page's "Run all" button.
- `GetExitCode()` (3.0.4+) is PHPUnit's exit code for the last run: `0` when it passed, `null` when nothing ran.
  After `RunAllTests()` it's the highest one, so `0` means that every folder passed. The page's pass/fail badge
  comes from it.
- `AddMagrathaTests()` (sic) registers the framework's own suites; `Admin` calls it on start.
- The commands need `exec()` and a PHPUnit (see above).
- **Only registered folders (2.4.0+).** `RunFolder()` and `GetTestsFromFolder()` take a registered test folder
  or a folder inside one; `RunFile()`, `RunFunction()` and `GetMethodsFromTest()` take a `*Test.php` file inside
  one. Paths are resolved with `realpath()` first, so `../` and symlinks pointing out are rejected. Anything else
  throws `MagratheaException("invalid test path")`; a `RunFunction()` name that isn't letters, digits and `_`
  throws `"invalid test function"`. Every argument is passed to the shell with `escapeshellarg()`. Folders you
  pass to `AddTest()` are trusted: don't register `/` or your app's root.

---

## Notes

- The framework's mocks are `Database::Instance()->Mock()`, `Singleton::MockClass()` (replace any singleton's instance), `ConfigApp::Mock()` and `MagratheaMail::Simulate()`.
- Prefer integration tests (real database, test schema) over mock-heavy unit tests for critical data paths.
- Always run tests against a dedicated test database — never the production database.
