<?php

use Magrathea\Config;

use Magrathea\Admin\AdminElements;
use Magrathea\Admin\AdminForm;
use Magrathea\Admin\AdminManager;
use Magrathea\Admin\AdminUrls;
use Magrathea\Admin\ConfigEditor;

$configControl = Config::Instance();
// the logic is in ConfigEditor: only the section's own keys are saved, never the form's fields, never a new section
$configEditor = new ConfigEditor();

$envs = $configControl->GetAvailableEnvironments();
$defaultEnv = $configControl->GetEnvironment();

$activeEnv = $_GET["env"] ?? null;
if(empty($activeEnv)) {
	$activeEnv = $defaultEnv;
}
$activeEnvName = is_string($activeEnv) ? $activeEnv : "";

AdminElements::Instance()->Header("Config");

if(@$_POST["magrathea-action"] === "config-save") {
	try{
		$saved = $configEditor->Save($_POST["magrathea_use_environment"] ?? null, $_POST);
		$success = true;
		// names only: the values are passwords and keys, and the log is a table anyone with User Logs reads
		AdminManager::Instance()->Log("config file saved", $saved["file"], [
			"section" => $saved["section"],
			"changed" => $saved["changed"],
			"cleaned" => $saved["cleaned"],
		]);
	} catch(Exception $ex) {
		\Magrathea\Debugger::Instance()->Error($ex);
		$saveError = $ex->getMessage();
		$success = false;
	}

	$elements = AdminElements::Instance();
	$elements->Buffer();
	if (@$success) {
		$elements->Alert("Config saved", "success");
	} else {
		$elements->Alert(htmlspecialchars((string)@$saveError), "danger");
	}
	$alertBox = $elements->Get();

}

?>

<div class="container">
	<?php if(@$alertBox) { echo $alertBox; } ?>

	<div class="card">
		<div class="card-header">
			Since v.2.1.18:
			<div class="card-close" aria-label="Close" onclick="closeCard(this);">&times;</div>
		</div>
		<div class="card-body config-form">
			<div class="row">
				<div class="col-12">
					Now you can use environment variables in your config files, starting with `$=`.
				</div>
			</div>
		</div>
	</div>

	<div class="card">
		<div class="card-header">
			Environments:
		</div>
		<div class="card-body config-form">
			<div class="row">
				<div class="col-6 offset-2">
					<?php
						$envForm = new AdminForm();
						$envForm->Build([
								[
									"key" => "config-env",
									"name" => "Environment",
									"type" => $envs,
									"size" => "col-6",
									"attributes" => [
										"onchange" => "selectChange(this);",
									],
								],
								[
									"key" => "default-env",
									"name" => "Default Env",
									"type" => "disabled",
									"size" => "col-6"
								]
							], ['config-env' => $activeEnvName, 'default-env' => $defaultEnv]
						)->Print();
					?>
				</div>
			</div>
		</div>
	</div>

	<?php if(!$configEditor->HasSection($activeEnvName)) { ?>
	<?php
		AdminElements::Instance()->ErrorCard(
			"Environment [".htmlspecialchars($activeEnvName)."] isn't in the config file. Choose one above.",
			"Unknown environment"
		);
	?>
	<?php } else { ?>
	<div class="card">
		<div class="card-header">
			<b><?=htmlspecialchars($activeEnvName)?></b> configuration:
		</div>
		<div class="card-body config-form">
			<div class="row">
				<div class="col-6 offset-2">
				<p class="text-muted">
					Values are saved as text, exactly as typed. To turn off a flag that the app checks with a plain
					<code>if</code>, leave it empty: the text <code>false</code> counts as true there.<br/>
					Saving rewrites the whole file: comments in it are lost.
				</p>
				<?php
					// reserved names (the form's own fields, written by 2.3.0 to 3.0.1) aren't shown: a save drops them
					$configFormData = $configEditor->Fields($activeEnvName);
					include("config/config-form.php");
				?>
				</div>
			</div>
		</div>
	</div>
	<?php } ?>

</div>

<script type="text/javascript">
	function selectChange(sel) {
		let env = $(sel).find(":selected").val();
		console.info('select: ', env);
		window.location.href = "<?=AdminUrls::Instance()->GetConfigUrl()?>" + env;
	}

	function saveConfig() {

	}
</script>

