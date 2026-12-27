<?php

use function Magrathea\p_r;

$testManager = \Magrathea\Tests\TestsManager::Instance();
$adminElements = \Magrathea\Admin\AdminElements::Instance();

$pageTitle = "Tests";
$adminElements->Header($pageTitle);

$tests = $testManager->GetTests();

$phpUnitError = null;
try {
	$testManager->GetPhpUnit();
} catch(\Magrathea\Exceptions\MagratheaException $ex) {
	$phpUnitError = $ex->getMessage();
}

?>
<style>
.ul-files {
	margin-left: 20px;
}
</style>


<div class="container">

	<?php if($phpUnitError) $adminElements->Alert(htmlspecialchars($phpUnitError), "danger", false); ?>

	<div class="card">
		<div class="card-header">
			All tests
			<div class="card-close" aria-label="Close" onclick="closeCard(this);">&times;</div>
		</div>
		<div class="card-body">
			<div class="row">
				<div class="col-4">
					<?php $adminElements->Button("Run all", "callRunAll('#test-results-all');", 'btn-primary w-100'); ?>
				</div>
				<div class="col-8" id="test-results-all"></div>
			</div>
		</div>
	</div>

	<?php
	$i=0;
	foreach($tests as $test) {
		$i++;
		$resultContainer = "test-results-".$i;
		?>
		<div class="card">
			<div class="card-header">
				<?=$test["name"]?>
				<div class="card-close" aria-label="Close" onclick="closeCard(this);">&times;</div>
			</div>
			<div class="card-body">
				<div class="row">
					<div class="col-4">
						<?php 
						foreach(array_values($test["folders"]) as $n => $folder) {
							$filesContainer = "files-folder-".$i."-".$n;
							$folderName = $testManager::TestFolderPrint($folder);
							$folderClick = 'viewFolder("'.$folder.'", "'.$resultContainer.'", "#'.$filesContainer.'");';
							$adminElements->Button('+', $folderClick, 'btn-action btn-primary');
							?>
								<b><?=$folderName?></b>
								<div id="<?=$filesContainer?>"></div>
							<?php
							$adminElements->Button("Run ".$folderName, "callRunFolder('".$folder."', '#".$resultContainer."');", 'btn-primary w-100');
						}
						?>
					</div>
					<div class="col-8" id="<?=$resultContainer?>">

					</div>
				</div>
			</div>
		</div>
		<?php	
	}
	?>

</div>

<script type="text/javascript">
	function callTestRun(data, containerShow) {
		return callAction("test-run", "POST", data)
			.then(rs => showOn(containerShow, rs) );
	}
	function callRunAll(containerShow) {
		callTestRun({ all: 1 }, containerShow);
	}
	function callRunFolder(folder, containerShow) {
		callTestRun({ folder }, containerShow);
	}
	function callRunFile(file, containerShow) {
		callTestRun({ file }, containerShow);
	}
	function callRunFunction(file, fn, containerShow) {
		callTestRun({ file, fn }, containerShow);
	}
	function viewFolder(folder, resultContainer, containerShow) {
		callAction("test-view-folder", "POST", { folder, container: resultContainer })
			.then(rs => showOn(containerShow, rs) );
	}
	function viewFile(file, resultContainer, containerShow) {
		callAction("test-view-methods", "POST", { file, container: resultContainer })
			.then(rs => { showOnVanilla(containerShow, rs, true) });
	}
	function expandFunctions(id) {
		console.info('expanding ' + id);
		$(id).slideDown('slow');
	}
</script>

