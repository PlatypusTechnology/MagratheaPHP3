<?php

use Magrathea\Admin\AdminCsrf;
use Magrathea\Admin\AdminForm;
use Magrathea\Admin\AdminManager;
use Magrathea\Admin\Start;
use Magrathea\Logger;
use Magrathea\Tests\TestsHelper;

// what a refusal answered, thrown instead of ending the request
class RefusedRequest extends \RuntimeException {}

class RefusalTestManager extends AdminManager {
	protected function EndRequest(string $body): never {
		throw new RefusedRequest($body);
	}
}

// records the log lines instead of writing them
class RefusalTestLogger extends Logger {
	public $file = null;
	public $lines = [];
	public function SetLogFile($name): Logger {
		$this->file = $name;
		return $this;
	}
	public function Log($logThis) {
		$this->lines[] = [$this->file, $logThis];
	}
}

// Start without the session and the database
class RefusalTestStart extends Start {
	protected function Initialize() { return $this; }
}

class adminRefusalTest extends \PHPUnit\Framework\TestCase {

	const TOKEN = "the-session-token";

	private $previousManager;
	private $previousLogger;
	private $previousSession;
	private $logger;

	protected function setUp(): void {
		parent::setUp();
		$this->previousManager = AdminManager::Instance();
		AdminManager::MockClass(RefusalTestManager::Instance());
		$this->previousLogger = Logger::Instance();
		$this->logger = RefusalTestLogger::Instance();
		$this->logger->file = null;
		$this->logger->lines = [];
		Logger::MockClass($this->logger);
		$this->previousSession = $_SESSION ?? null;
		$_SESSION = ["magrathea_csrf_token" => self::TOKEN];
		$_POST = [];
		$_SERVER["REQUEST_METHOD"] = "POST";
		$_SERVER["REQUEST_URI"] = "/magrathea.php?magrathea_page=config";
		unset($_SERVER["HTTP_X_MAGRATHEA_CSRF_TOKEN"]);
		http_response_code(200);
	}
	protected function tearDown(): void {
		AdminManager::MockClass($this->previousManager);
		Logger::MockClass($this->previousLogger);
		if($this->previousSession === null) unset($_SESSION);
		else $_SESSION = $this->previousSession;
		$_POST = [];
		unset($_SERVER["REQUEST_METHOD"], $_SERVER["REQUEST_URI"], $_SERVER["HTTP_X_MAGRATHEA_CSRF_TOKEN"]);
		http_response_code(200);
		parent::tearDown();
	}

	// runs the private CheckCsrf(): the refusal's body, or null when the request goes on
	private function CheckCsrf(): ?string {
		try {
			(new \ReflectionMethod(Start::class, "CheckCsrf"))->invoke(RefusalTestStart::Instance());
			return null;
		} catch(RefusedRequest $refused) {
			return $refused->getMessage();
		}
	}

	function testPermissionDeniedAnswers403() {
		TestsHelper::Print("testing PermissionDenied() answers 403 with \"Permission denied!\"...");
		try {
			AdminManager::Instance()->PermissionDenied();
			$this->fail("PermissionDenied() went on");
		} catch(RefusedRequest $refused) {
			$this->assertSame("Permission denied!", $refused->getMessage());
		}
		$this->assertSame(403, http_response_code());
	}

	function testFailedCsrfCheckAnswers403WithItsOwnMessage() {
		TestsHelper::Print("testing a failed CSRF check answers 403, says to reload, and is logged...");
		$_POST["magrathea_csrf_token"] = "a-stale-token";
		$body = $this->CheckCsrf();
		$this->assertSame(Start::CSRF_FAILED_MESSAGE, $body);
		$this->assertSame(403, http_response_code());
		$this->assertStringContainsString("Reload the page", $body);
		$this->assertStringNotContainsString("Permission denied", $body);
		$this->assertStringNotContainsStringIgnoringCase("expire", $body);
		$this->assertSame([["csrf", "CSRF check failed for /magrathea.php?magrathea_page=config"]], $this->logger->lines);
	}

	function testMissingOrMalformedTokensAreRefused() {
		TestsHelper::Print("testing a missing, empty or array CSRF token is refused with 403, not a TypeError...");
		foreach([[], ["magrathea_csrf_token" => ""], ["magrathea_csrf_token" => [self::TOKEN]]] as $post) {
			http_response_code(200);
			$_POST = $post;
			$this->assertSame(Start::CSRF_FAILED_MESSAGE, $this->CheckCsrf(), var_export($post, true));
			$this->assertSame(403, http_response_code());
		}
		// no token in the session (never issued): refused too
		$_SESSION = [];
		$_POST = ["magrathea_csrf_token" => self::TOKEN];
		$this->assertSame(Start::CSRF_FAILED_MESSAGE, $this->CheckCsrf());
		$this->assertCount(4, $this->logger->lines);
	}

	function testValidTokenAndGetGoOn() {
		TestsHelper::Print("testing a valid CSRF token (field or header) and GET requests go on...");
		$_POST["magrathea_csrf_token"] = self::TOKEN;
		$this->assertNull($this->CheckCsrf());
		$_POST = [];
		$_SERVER["HTTP_X_MAGRATHEA_CSRF_TOKEN"] = self::TOKEN;
		$this->assertNull($this->CheckCsrf());
		unset($_SERVER["HTTP_X_MAGRATHEA_CSRF_TOKEN"]);
		$_SERVER["REQUEST_METHOD"] = "GET";
		$this->assertNull($this->CheckCsrf());
		$this->assertSame(200, http_response_code());
		$this->assertSame([], $this->logger->lines);
	}

	function testFormPrintsTheTokenLast() {
		TestsHelper::Print("testing AdminForm prints the CSRF token as its last field, so no field can override it...");
		$form = new AdminForm();
		ob_start();
		try {
			$form->Build([
				["key" => "magrathea_csrf_token", "name" => "a config key with the token's name", "type" => "text"],
				["key" => "db_host", "name" => "db_host", "type" => "text"],
				["key" => "id", "type" => "hidden"],
			], ["magrathea_csrf_token" => "a-stale-token", "db_host" => "localhost", "id" => 1])->Print();
		} finally {
			$output = ob_get_clean();
		}
		$this->assertStringContainsString("a-stale-token", $output);
		// PHP keeps the last field with a name: it must be the session's token
		preg_match_all('/<input[^>]*name="magrathea_csrf_token"[^>]*>/', $output, $tokens);
		$this->assertCount(2, $tokens[0]);
		$this->assertStringContainsString('value="'.AdminCsrf::Instance()->GetToken().'"', end($tokens[0]));
		$this->assertMatchesRegularExpression('/<input type="hidden" name="magrathea_csrf_token" value="'.self::TOKEN.'" \/>\s*<\/form>\s*$/', $output);
	}

}
