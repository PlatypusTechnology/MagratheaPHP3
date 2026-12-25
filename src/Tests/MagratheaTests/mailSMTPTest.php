<?php

use Magrathea\Debugger;
use Magrathea\MagratheaMailSMTP;
use Magrathea\Tests\TestsHelper;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;

// MagratheaMailSMTP on the installed PHPMailer, sending to a local server (test-dump/smtp-server.php).
// The server has no TLS: STARTTLS and SMTPS are only checked as settings.
class mailSMTPTest extends \PHPUnit\Framework\TestCase {

	private $server = null;
	private array $pipes = [];
	private $debugType;

	protected function setUp(): void {
		parent::setUp();
		// a failed Send() goes to the Debugger, which writes a log file in the type other tests may leave
		$this->debugType = Debugger::Instance()->GetType();
		Debugger::Instance()->SetType(Debugger::NONE);
	}

	protected function tearDown(): void {
		if($this->server) {
			foreach($this->pipes as $pipe) fclose($pipe);
			proc_terminate($this->server);
			proc_close($this->server);
			$this->server = null;
		}
		Debugger::Instance()->SetType($this->debugType);
		parent::tearDown();
	}

	private function StartServer(): int {
		$this->server = proc_open(
			[PHP_BINARY, __DIR__."/test-dump/smtp-server.php"],
			[1 => ["pipe", "w"], 2 => ["pipe", "w"]],
			$this->pipes
		);
		$port = (int)fgets($this->pipes[1]);
		$this->assertGreaterThan(0, $port, "the SMTP server started");
		return $port;
	}

	private function Received(): array {
		return json_decode(stream_get_contents($this->pipes[1]), true);
	}

	private function Mail(int $port, array $smtp = []): MagratheaMailSMTP {
		$mail = new MagratheaMailSMTP();
		$mail->SetSMTPArray([
			"smtp_host" => "127.0.0.1",
			"smtp_port" => $port,
			"smtp_username" => "ford",
			"smtp_password" => "towel",
			...$smtp,
		]);
		$mail->SetTo("arthur@example.com")
			->SetFrom("ford@example.com")
			->SetSubject("Não entre em pânico")
			->SetHTMLMessage("<p>Até mais, e obrigado pelos peixes</p>");
		return $mail;
	}

	function testLoadSMTP() {
		TestsHelper::Print("testing the settings LoadSMTP() gives PHPMailer...");
		$mail = new MagratheaMailSMTP();
		$smtp = $mail->SetSMTP("smtp.example.com", 587, "ford", "towel")->LoadSMTP();
		$this->assertInstanceOf(PHPMailer::class, $smtp);
		$this->assertSame("smtp", $smtp->Mailer);
		$this->assertTrue($smtp->SMTPAuth);
		$this->assertSame("smtp.example.com", $smtp->Host);
		$this->assertSame(587, $smtp->Port);
		$this->assertSame("ford", $smtp->Username);
		$this->assertSame("towel", $smtp->Password);
		$this->assertSame(PHPMailer::ENCRYPTION_STARTTLS, $smtp->SMTPSecure);

		$smtp = $mail->SetSMTP("smtp.example.com", 465, "ford", "towel")->LoadSMTP();
		$this->assertSame(PHPMailer::ENCRYPTION_SMTPS, $smtp->SMTPSecure);

		$smtp = $this->Mail(2525, ["smtp_encryption" => PHPMailer::ENCRYPTION_STARTTLS])->LoadSMTP();
		$this->assertSame(PHPMailer::ENCRYPTION_STARTTLS, $smtp->SMTPSecure);
	}

	function testSend() {
		TestsHelper::Print("testing an e-mail sent through SMTP...");
		$mail = $this->Mail($this->StartServer(), ["smtp_encryption" => "none"]);
		$this->assertTrue($mail->Send());

		$received = $this->Received();
		$this->assertSame("ford", $received["user"]);
		$this->assertSame("ford@example.com", $received["from"]);
		$this->assertSame(["arthur@example.com"], $received["to"]);

		$data = $received["data"];
		$this->assertStringContainsString("To: arthur@example.com\r\n", $data);
		$this->assertStringContainsString("Reply-To: ford@example.com\r\n", $data);
		$this->assertMatchesRegularExpression('/^Subject: (.+(?:\r\n\s.+)*)/m', $data);
		$this->assertSame("Não entre em pânico", iconv_mime_decode_headers($data, 0, "UTF-8")["Subject"]);

		preg_match_all('/Content-Type: (text\/\w+); charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n(.+?)\r\n\r\n/s', $data, $parts);
		$this->assertSame(["text/plain", "text/html"], $parts[1]);
		$this->assertSame("Até mais, e obrigado pelos peixes", trim(base64_decode($parts[2][0])));
		$this->assertSame("<p>Até mais, e obrigado pelos peixes</p>", trim(base64_decode($parts[2][1])));
	}

	function testSendToManyWithReplyTo() {
		TestsHelper::Print("testing an SMTP e-mail with many recipients and reply-tos...");
		$mail = $this->Mail($this->StartServer(), ["smtp_encryption" => "none"]);
		$mail->SetTo(["arthur@example.com", "trillian@example.com"])
			->SetReplyTo(["zaphod@example.com", "marvin@example.com"]);
		$this->assertTrue($mail->Send());

		$received = $this->Received();
		$this->assertSame(["arthur@example.com", "trillian@example.com"], $received["to"]);
		$this->assertStringContainsString("To: arthur@example.com, trillian@example.com\r\n", $received["data"]);
		$this->assertStringContainsString("Reply-To: zaphod@example.com, marvin@example.com\r\n", $received["data"]);
	}

	function testValidationErrorAfterSend() {
		TestsHelper::Print("testing that a reused SMTP e-mail keeps its validation error...");
		$mail = $this->Mail(1)->Simulate();
		$this->assertTrue($mail->Send());
		$this->assertFalse($mail->SetSubject("")->Send());
		$this->assertSame("E-mail subject empty!", $mail->GetError());
	}

	function testSendRefusedLogin() {
		TestsHelper::Print("testing that a refused SMTP login throws PHPMailer's exception...");
		$mail = $this->Mail($this->StartServer(), ["smtp_encryption" => "none", "smtp_password" => "vogon"]);
		$this->expectException(PHPMailerException::class);
		$mail->Send();
	}

	function testSimulateDoesNotConnect() {
		TestsHelper::Print("testing that a simulated SMTP e-mail connects to nothing...");
		// port 1: a connection attempt would throw
		$this->assertTrue($this->Mail(1)->Simulate()->Send());
	}

	function testInfoHidesPassword() {
		TestsHelper::Print("testing that the SMTP e-mail's info doesn't have the password...");
		$mail = $this->Mail(587);
		$info = $mail->GetInfo();
		$this->assertSame("arthur@example.com", $info["to"]);
		$this->assertSame("ford", $info["smtp_username"]);
		$this->assertArrayNotHasKey("smtp_password", $info);
		$this->assertStringContainsString("arthur@example.com", (string)$mail);
		$this->assertStringNotContainsString("towel", (string)$mail);
		$this->assertSame("towel", $mail->LoadSMTP()->Password, "it's still used to send");

		$this->assertNull((new MagratheaMailSMTP())->GetInfo()["to"], "without SMTP settings");
	}

	function testValidation() {
		TestsHelper::Print("testing the SMTP e-mail validation...");
		$mail = $this->Mail(465, ["smtp_host" => ""]);
		$this->assertFalse($mail->Send());
		$this->assertStringContainsString("[smtp_host] is empty", $mail->GetError());

		$mail = new MagratheaMailSMTP();
		$this->assertFalse($mail->Send());
		$this->assertSame("Message is null", $mail->GetError());
	}

}
