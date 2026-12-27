<?php

use Magrathea\Tests\TestsManager;
use Magrathea\Exceptions\MagratheaException;

$testManager = TestsManager::Instance();

//p_r($_POST);

//echo MagratheaPHP::Instance()->magRoot;


$printResponse = function($response, $exitCode) {
	if ($exitCode === null) {
		echo " <span class='badge bg-secondary'>nothing ran</span>";
	} else if ($exitCode === 0) {
		echo " <span class='badge bg-success'>passed</span>";
	} else {
		echo " <span class='badge bg-danger'>failed (exit code ".(int)$exitCode.")</span>";
	}
	echo '<pre class="code">';
	foreach ($response as $line) {
		echo htmlspecialchars($line) . PHP_EOL;
	}
	echo '</pre>';
};

// a long run would hold the session's lock, and with it the user's other admin requests. Nothing after this writes to it
session_write_close();

// TestsManager only runs paths inside the registered test folders
try {
	if (@$_POST["all"]) {
		$response = $testManager->RunAllTests();
		echo "<span class='test-desc'>Testing everything</span>";
		$printResponse($response, $testManager->GetExitCode());
	}

	$file = @$_POST["file"];
	if ($file) {
		$fn = @$_POST["fn"];
		if ($fn) {
			$response = $testManager->RunFunction($file, $fn);
			echo "<span class='test-desc'>Testing function [".htmlspecialchars($testManager::TestFolderPrint($file)."::".$fn)."]</span>";
		} else {
			$response = $testManager->RunFile($file);
			echo "<span class='test-desc'>Testing file [".htmlspecialchars($testManager::TestFolderPrint($file))."]</span>";
		}
		$printResponse($response, $testManager->GetExitCode());
	}

	$folder = @$_POST["folder"];
	if ($folder) {
		$response = $testManager->RunFolder($folder);
		echo "<span class='test-desc'>Testing folder [".htmlspecialchars($testManager::TestFolderPrint($folder))."]</span>";
		$printResponse($response, $testManager->GetExitCode());
	}
} catch(MagratheaException $ex) {
	echo "<span class='test-desc'>".htmlspecialchars($ex->getMessage())."</span>";
}
