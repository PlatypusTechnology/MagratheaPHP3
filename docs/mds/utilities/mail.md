# MagratheaMail — Email Functionality

**Files:** `src/MagratheaMail.php`, `src/MagratheaMailSMTP.php`
**Namespace:** `Magrathea`

Email sending with support for both PHP's native `mail()` and SMTP via PHPMailer. Supports HTML and plain-text messages, multiple recipients, simulation mode, and fluent interface.

---

## MagratheaMail (Native mail())

### Properties

| Property | Type | Description |
|----------|------|-------------|
| `$to` | `string` | Recipient(s) |
| `$from` | `string` | Sender address |
| `$replyTo` | `string` | Reply-to address |
| `$htmlMessage` | `string` | HTML email body |
| `$txtMessage` | `string` | Plain-text email body |
| `$subject` | `string` | Email subject |
| `$error` | `string` | Last error message |
| `$simulate` | `bool` | If true, don't actually send |

---

### Methods

#### `SetTo(string|array $var): MagratheaMail`
Set the recipient(s). Pass a string address or an array of addresses. They all go in the same message's `To`, so they see each other.

```php
$mail->SetTo("john@example.com");
$mail->SetTo(["a@example.com", "b@example.com"]);
```

#### `SetFrom(string $from, ?string $reply = null): MagratheaMail`
Set the sender address and optional reply-to. Without it, a reply-to already set is kept; the default is the sender.

```php
$mail->SetFrom("noreply@myapp.com", "support@myapp.com");
```

#### `SetReplyTo(string|array $var): MagratheaMail`
Set only the reply-to address(es).

```php
$mail->SetReplyTo("support@myapp.com");
```

#### `SetSubject(string $subject): MagratheaMail`

```php
$mail->SetSubject("Welcome to MyApp!");
```

#### `SetHTMLMessage(string $message): MagratheaMail`
Set the HTML version of the email body.

```php
$mail->SetHTMLMessage("<h1>Hello!</h1><p>Welcome aboard.</p>");
```

#### `SetTXTMessage(string $message): MagratheaMail`
Set the plain-text fallback version.

```php
$mail->SetTXTMessage("Hello! Welcome aboard.");
```

#### `SetNewEmail(string $to, string $from, string $subject): MagratheaMail`
Convenience method to set recipient, sender, and subject in one call.

```php
$mail->SetNewEmail("user@example.com", "noreply@myapp.com", "Your account");
```

#### `Simulate(): MagratheaMail`
Enable simulation mode — all other methods work normally but `Send()` does not actually deliver the email.

```php
$mail->Simulate(); // safe for dev/testing
```

#### `Validate(): bool`
Validates that required fields (to, from, subject) are set. `MagratheaMailSMTP` also requires a message and the SMTP settings.

```php
if (!$mail->Validate()) {
    echo $mail->GetError();
}
```

#### `Send(): bool`
Send the email. Returns `true` on success, `false` on failure.

```php
$result = $mail->Send();
if (!$result) {
    Logger::Instance()->Log("Email failed: " . $mail->GetError());
}
```

#### `GetError(): string`
Returns the last error message from a failed send, or an empty string.

#### `GetInfo(): array`
Returns the current email data as an array (`from`, `to`, `subject`, `message`). `MagratheaMailSMTP` adds the SMTP settings, except the password.

#### `__toString(): string`
Returns a readable summary of the email object.

---

### Basic Email Example

```php
use Magrathea\MagratheaMail;

$mail = new MagratheaMail();
$mail->SetTo("customer@example.com")
     ->SetFrom("noreply@myshop.com")
     ->SetSubject("Order Confirmation #12345")
     ->SetHTMLMessage("
         <h2>Thank you for your order!</h2>
         <p>Your order #12345 has been received.</p>
     ")
     ->SetTXTMessage("Thank you for your order! Order #12345 has been received.")
     ->Send();
```

---

## MagratheaMailSMTP (SMTP via PHPMailer)

For production use, SMTP is more reliable than PHP's native `mail()`.

### Usage

SMTP settings are never read from the config automatically: pass them with `SetSMTP()` or `SetSMTPArray()`. The key names in `magrathea.conf` are up to the project:

```ini
[production]
smtp_host = "smtp.gmail.com"
smtp_port = 587
smtp_user = "myapp@gmail.com"
smtp_pass = "$=SMTP_PASSWORD"
```

```php
use Magrathea\Config;
use Magrathea\Logger;
use Magrathea\MagratheaMailSMTP;

$config = Config::Instance();
$mail = new MagratheaMailSMTP();
$mail->SetSMTP($config->Get("smtp_host"), $config->Get("smtp_port"), $config->Get("smtp_user"), $config->Get("smtp_pass"));
$mail->SetFrom("noreply@myapp.com")
     ->SetTo("customer@example.com")
     ->SetSubject("Password Reset")
     ->SetHTMLMessage("<p>Click <a href='...'>here</a> to reset your password.</p>");
if (!$mail->Send()) {
    Logger::Instance()->Log("Email failed: " . $mail->GetError());
}
```

`MagratheaMailSMTP` shares the fluent interface of `MagratheaMail` but sends through the SMTP server using PHPMailer. `Send()` returns `false` when validation fails (`GetError()` says why); a failed connection, login or delivery throws PHPMailer's exception.

---

### SMTP Array Configuration

`SetSMTPArray()` takes the settings as an array. `smtp_host`, `smtp_port`, `smtp_username` and `smtp_password` are required.

```php
$mail = new MagratheaMailSMTP();
$mail->SetSMTPArray([
    "smtp_host"       => "smtp.sendgrid.net",
    "smtp_port"       => 2525,
    "smtp_username"   => "apikey",
    "smtp_password"   => $_ENV["SENDGRID_KEY"],
    "smtp_encryption" => "tls", // optional: "tls" (STARTTLS) or "ssl" (SMTPS)
]);
```

Without `smtp_encryption`, port `587` uses STARTTLS and every other port SMTPS.

---

## Development Pattern: Simulate in Non-Production

```php
use Magrathea\MagratheaMail;
use Magrathea\Config;

$mail = new MagratheaMail();

// Only actually send in production
if (Config::Instance()->GetEnvironment() !== "production") {
    $mail->Simulate();
}

$mail->SetTo($user->email)
     ->SetFrom("noreply@myapp.com")
     ->SetSubject("Welcome!")
     ->SetHTMLMessage(renderTemplate("welcome.html", ["user" => $user]))
     ->Send();
```

---

## Notes

- Both classes implement the same fluent interface, making them interchangeable.
- `Simulate()` is ideal for development — `Send()` validates the email and returns `true` without sending or logging it.
- SMTP is recommended for production to avoid relying on server-level `sendmail` configuration.
- PHPMailer is bundled as a Composer dependency (`phpmailer/phpmailer ^6.9.1||^7.4`). Use 7.4 or newer: every 6.x and 7.0–7.3 release has known vulnerabilities. If the project's lock file has an older one, `composer update platypustechnology/magratheaphp` alone keeps it; add `-W`, and check with `composer show phpmailer/phpmailer`.
