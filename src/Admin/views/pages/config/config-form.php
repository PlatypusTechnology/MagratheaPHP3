<?php

use Magrathea\Admin\AdminForm;

// $configFormData: ConfigEditor::Fields(), the section without the form's own fields (ConfigEditor::RESERVED)
$formData = [];
foreach ($configFormData as $item => $value) {
	// several values (`key[] = …`) don't fit a text box: shown, read-only, and a save keeps them
	$isList = is_array($value);
	if($isList) $configFormData[$item] = implode(", ", $value);
	array_push($formData,
		[
			"name" => $item,
			"key" => $item,
			"type" => $isList ? "disabled" : "text",
			"size" => "col-sm-12 col-xs-12 inline-form",
		]
	);
}

array_push(
	$formData,
	[
		"name" => "magrathea_use_environment",
		"key" => "magrathea_use_environment",
		"type" => "hidden",
	],
	[
		"name" => "magrathea-action",
		"key" => "magrathea-action",
		"type" => "hidden",
	]
);
$configFormData["magrathea-action"] = "config-save";
$configFormData["magrathea_use_environment"] = $activeEnvName;

array_push(
	$formData,
	[
		"name" => "Save",
		"type" => "submit",
		"key" => "config-save",
		"size" => "col-6 offset-6",
		"class" => "btn-success w-100"
	]
);
$configForm = new AdminForm();
$configForm->defaultSize = "col-6";
$configForm->Build($formData, $configFormData)->Print();


