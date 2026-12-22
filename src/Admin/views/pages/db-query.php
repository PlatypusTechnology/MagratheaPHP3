<?php

use function Magrathea\p_r;

$dbManager = Magrathea\Admin\AdminDatabase::Instance();
$adminElements = \Magrathea\Admin\AdminElements::Instance();

$adminElements->Header("Run Query");

?>

<div class="container">
	<div class="card">
		<div class="card-header">
			Tables
		</div>
		<div class="card-body">
			<div class="row">
				<div class="col-12">
					<?php
					$adminElements->Checkbox(
						"all-tables", "Show All Tables", 
						true, false, [], true,
						["onchange" => "loadTables();"]);
					?>
				</div>
				<div class="col-3 table-list border-end p-0" id="show-tables">
				</div>
				<div class="col-9">
					<div class="form-group">
						<label for="query">Query</label>
						<textarea class="form-control" id="query"></textarea>
					</div>
					<div class="right">
					<?php
					$goClick = "RunQuery();";
					$adminElements->Button("Execute", $goClick, ["btn-success"]);
					?>
					</div>
				</div>
			</div>
		</div>
	</div>

	<div id="query-responses"></div>

</div>

<script type="text/javascript">
function loadTables() {
	let showAll = jQuery("#all-tables").is(":checked");
	callAction("tables-view&show-all=" + showAll)
		.then(rs => showOn("#show-tables", rs));
}
function tableClick(table) {
	let query = "SELECT * FROM " + table + " LIMIT 50";
	$("#query").val(query);
}
function RunQuery() {
	let q = $("#query").val();
	if(!q) return;
	callAction("query-run-card", "POST", { q })
		.then(
			(rs) => $("#query-responses").prepend(rs),
			(err) => $("#query-responses").prepend(QueryFailedCard(err, q, false))
		);
}
// SQL that isn't read-only comes back as a confirmation card: it posts the SQL it shows (not the textarea's) again.
// If that request fails, the confirmation stays, under the error card
function ConfirmQuery(el) {
	let card = $(el).closest(".card");
	let q = $(card).find(".confirm-sql").val();
	callAction("query-run-card", "POST", { q, confirm: "1" })
		.then(
			(rs) => $(card).replaceWith(rs),
			(err) => $(card).before(QueryFailedCard(err, null, true))
		);
}
// A query-run-card request that failed (4xx/5xx, or no response), as a card where its result would be: callAction()'s
// toast goes away, and a web server's 500 page says nothing about the query. A query that fails comes back inside
// the card (HTTP 200), so a failed request never got that far. Built as text, never as HTML.
// sql: shown in the card (null when the confirmation card above it shows it); confirmed: it was the "Run it" post
function QueryFailedCard(err, sql, confirmed) {
	let { status, text } = requestErrorSummary(err);
	let card = $('<div class="card">'
		+ '<div class="card-header error">ERROR! Query request failed'
		+ '<div class="card-close" aria-label="Close" onclick="closeCard(this);">&times;</div></div>'
		+ '<div class="card-body"></div></div>');
	let body = card.find(".card-body");
	if(sql) body.append($('<pre class="code-light"></pre>').text(sql));
	let alert = $('<div class="alert alert-danger" role="alert"></div>').append($("<b></b>").text(status));
	if(text) alert.append("<br/>", $("<span></span>").text(text));
	body.append(alert);
	body.append($('<div class="alert alert-warning" role="alert"></div>').text(confirmed
		? "Statements may have run before it failed (there's no transaction): check the database before you run it again."
		: "Nothing was written: SQL that isn't read-only runs only after you confirm it."));
	body.append($("<p></p>").text(
		"The Queries page reports a failing query inside its result, so this request never reached the query runner, "
		+ "or PHP died before answering. A web application firewall (such as ModSecurity) refusing a request with SQL in it, "
		+ "a timeout and a PHP process killed by the host all look like this: the web server's error log says which."));
	return card;
}

afterLoad().then( loadTables );
</script>

