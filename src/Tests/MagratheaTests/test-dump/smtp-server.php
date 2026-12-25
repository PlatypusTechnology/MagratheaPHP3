<?php
/**
 * One-session SMTP server for mailSMTPTest.php: no TLS, AUTH LOGIN/PLAIN with user "ford", password "towel".
 * Prints its port on the first line, then, when the session ends, what it received as JSON.
 */
$server = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
if(!$server) {
	fwrite(STDERR, $errstr);
	exit(1);
}
echo substr(strrchr(stream_socket_get_name($server, false), ":"), 1)."\n";

$conn = @stream_socket_accept($server, 10);
if(!$conn) exit(1);
stream_set_timeout($conn, 10);

$session = ["user" => null, "from" => null, "to" => [], "data" => ""];
$reply = function($line) use ($conn) { fwrite($conn, $line."\r\n"); };
$login = function($user, $pass) use (&$session, $reply) {
	$session["user"] = $user;
	$reply($user === "ford" && $pass === "towel" ? "235 ok" : "535 bad credentials");
};

$reply("220 localhost ESMTP");
while(($line = fgets($conn)) !== false) {
	$line = rtrim($line, "\r\n");
	$command = strtoupper($line);
	if(str_starts_with($command, "EHLO")) {
		$reply("250-localhost");
		$reply("250 AUTH LOGIN PLAIN");
	} elseif($command === "AUTH LOGIN") {
		$reply("334 ".base64_encode("Username:"));
		$user = base64_decode(trim(fgets($conn)));
		$reply("334 ".base64_encode("Password:"));
		$login($user, base64_decode(trim(fgets($conn))));
	} elseif(str_starts_with($command, "AUTH PLAIN")) {
		$encoded = trim(substr($line, 10));
		if($encoded === "") {
			$reply("334 ");
			$encoded = trim(fgets($conn));
		}
		[, $user, $pass] = explode("\0", base64_decode($encoded));
		$login($user, $pass);
	} elseif(preg_match('/^MAIL FROM:<(.*?)>/i', $line, $match)) {
		$session["from"] = $match[1];
		$reply("250 ok");
	} elseif(preg_match('/^RCPT TO:<(.*?)>/i', $line, $match)) {
		$session["to"][] = $match[1];
		$reply("250 ok");
	} elseif($command === "DATA") {
		$reply("354 go ahead");
		while(($data = fgets($conn)) !== false && rtrim($data, "\r\n") !== ".") {
			$session["data"] .= $data;
		}
		$reply("250 queued");
	} elseif($command === "QUIT") {
		$reply("221 bye");
		break;
	} else {
		$reply("250 ok");
	}
}
echo json_encode($session);
