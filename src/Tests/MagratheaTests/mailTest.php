<?php

namespace Magrathea {
	// MagratheaMail calls mail() unqualified, so this one answers for it: no test sends a real e-mail
	function mail($to, $subject, $message, $headers) {
		\mailTest::$sent[] = ["to" => $to, "subject" => $subject, "message" => $message, "headers" => $headers];
		return true;
	}
}

namespace {

use Magrathea\MagratheaMail;
use Magrathea\Tests\TestsHelper;

class mailTest extends \PHPUnit\Framework\TestCase {

	public static array $sent = [];

	protected function setUp(): void {
		parent::setUp();
		self::$sent = [];
	}

	function testReplyTo() {
		TestsHelper::Print("testing the e-mail's reply-to...");
		$mail = new MagratheaMail();
		$this->assertSame("ford@example.com", $mail->SetFrom("ford@example.com")->replyTo, "the sender by default");
		$this->assertSame("zaphod@example.com", $mail->SetFrom("zaphod@example.com")->replyTo, "the default follows the sender");
		$this->assertSame("marvin@example.com", $mail->SetFrom("ford@example.com", "marvin@example.com")->replyTo);
		$this->assertSame("marvin@example.com", $mail->SetFrom("zaphod@example.com")->replyTo, "an explicit one is kept");

		$mail = (new MagratheaMail())->SetReplyTo("marvin@example.com")->SetFrom("ford@example.com");
		$this->assertSame("marvin@example.com", $mail->replyTo, "set before the sender");
	}

	function testSendToMany() {
		TestsHelper::Print("testing an e-mail to many recipients...");
		$mail = (new MagratheaMail())
			->SetNewEmail(["arthur@example.com", "trillian@example.com"], "ford@example.com", "Don't panic")
			->SetReplyTo(["zaphod@example.com", "marvin@example.com"])
			->SetTXTMessage("Bring a towel");
		$this->assertTrue($mail->Send());
		$this->assertCount(1, self::$sent);
		$this->assertSame("arthur@example.com, trillian@example.com", self::$sent[0]["to"]);
		$this->assertStringContainsString("From: ford@example.com\r\n", self::$sent[0]["headers"]);
		$this->assertStringContainsString("Reply-To: zaphod@example.com, marvin@example.com\r\n", self::$sent[0]["headers"]);
	}

	function testEmptySubject() {
		TestsHelper::Print("testing an e-mail without a subject...");
		$mail = (new MagratheaMail())->SetTo("arthur@example.com")->SetFrom("ford@example.com")->SetTXTMessage("Bring a towel");
		$this->assertSame("", $mail->GetError(), "no error yet");
		$this->assertFalse($mail->Send());
		$this->assertSame("E-mail subject empty!", $mail->GetError());
		$this->assertCount(0, self::$sent);
	}

}

}
