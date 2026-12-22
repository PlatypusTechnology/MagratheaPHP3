function showToast(message, title="Error", isError=false) {
	let toast = $("#bread-pack .toast").clone();
	$(toast.find(".toast-title")).html(title);
	$(toast.find(".toast-body")).html(message);
	$(toast).appendTo("#toast-container");
	if(isError) {
		$(toast).addClass("toast-error");
	}
	$(toast).addClass("show");
	window.scrollTo(0,0);
}
function closeToast(el) {
	let toast = $(el).parents().eq(1);
	$(toast).removeClass("show");
}

function closeCard(element) {
	let card = $(element).parent().parent();
	$(card).slideUp('slow');
}

function closeAlert(element) {
	let card = $(element).parent();
	$(card).slideUp('slow');
}

// the raw/table switch of a query result (AdminElements::QueryResults())
function switchRs(el) {
	let cardBody = $(el).closest(".card-body");

	let tableRs = $(cardBody).find('.rs-table');
	let rawRs = $(cardBody).find('.rs-raw');
	$(tableRs).slideToggle('slow');
	$(rawRs).slideToggle('slow');
}

function showOn(container, rs, debug=false) {
	if(debug) {
		console.info("["+container+"]", rs);
	}
	$(container).html(rs);
	$(container).show('slow');
}
function addTo(container, rs, first=true, debug=false) {
	if(debug) {
		console.info("["+container+"]", rs);
	}
	if(first) {
		$(container).prepend(rs);
	} else {
		$(container).append(rs);
	}
}
function showOnVanilla(container, rs, debug=false) {
	if(debug) {
		console.info("["+container+"]", rs);
	}
	document.getElementById(container).innerHTML = rs;
}
function showLoading() {
	$("#loading").slideDown();
}
function hideLoading() {
	$("#loading").slideUp();
}

// as presented by Google's Bard
function arrayToObject(array) {
	return array.reduce((obj, item) => ({...obj, [item]: item}), {});
}

function getCurrentPage() {
	// Returns the full url with subfolders, without query string
	let path = window.location.pathname;
	// Remove trailing slash except for root
	if (path.length > 1 && path.endsWith('/')) {
		path = path.slice(0, -1);
	}
	return window.location.origin + path;
}

function ucfirst(string) {
	return string.charAt(0).toUpperCase() + string.slice(1);
}

// what ajax() rejects with: the status text, the HTTP status (0: no response), the JSON body (if any) and the raw body
function ajaxError(jqXHR) {
	return {
		error: jqXHR.statusText,
		status: jqXHR.status,
		data: jqXHR.responseJSON,
		body: jqXHR.responseText,
	};
}

// a failed request (ajaxError()'s object) as { status, text }: its status and the start of its body, as text
// (an HTML error page is parsed in an inert document, never rendered); text is "" without a body
function requestErrorSummary(err) {
	let status = err.status ? ("HTTP " + err.status + " " + (err.error || "")).trim() : "no response from the server";
	let text = "";
	if(err.body) {
		text = new DOMParser().parseFromString(err.body, "text/html").body.textContent;
		text = text.replace(/\s+/g, " ").trim();
		if(text.length > 300) text = text.substring(0, 300) + "…";
	}
	return { status, text };
}

// a failed request as an error toast: requestErrorSummary()'s status and text
function showRequestError(name, err) {
	let escape = (str) => $("<span>").text(str).html();
	let { status, text } = requestErrorSummary(err);
	let message = "<b>" + escape(status) + "</b>" + (text ? "<br/>" + escape(text) : "");
	showToast(message, escape(name) + " failed", true);
}

function ajax(method, url, payload, authorization, debug=false) {
	showLoading();
	if(debug) console.info("Calling ["+method+"]"+url+" with payload", payload);
	let fail = (reject) => (err) => {
		console.error("["+method+"] "+url+" failed: HTTP "+err.status+" "+err.statusText, err.responseText);
		reject(ajaxError(err));
	};
	return new Promise(function(resolve, reject) {
		switch(method.toUpperCase()) {
			case "POST":
				payload = Object.assign({}, payload, {
					magrathea_csrf_token: (typeof magrathea_csrf_token !== "undefined") ? magrathea_csrf_token : null,
				});
				$.post(url, payload, (rs) => resolve(rs))
				.fail(fail(reject))
				.always(() => hideLoading());
				break;
			default:
			case "GET":
				if(payload != null) {
					let queryString = Object.entries(payload)
					.map(([key, value]) => encodeURIComponent(key) + '=' + encodeURIComponent(value))
					.join('&');
					url = url + '&' + queryString;
				}
				$.get(url, (rs) => resolve(rs))
				.fail(fail(reject))
				.always(() => hideLoading());
		}
  });
}

function ajaxApi(method, url, payload, authorization, debug=false, withStatus=false) {
	showLoading();
	if(debug) console.info("Calling api ["+method+"]"+url+" with payload", payload);
	return new Promise(function(resolve, reject) {
		let ajaxData = {
			url: url,
			method,
			type: method,
			data: payload,
			dataType: 'json',
			success: function(response, _textStatus, jqXHR) {
				hideLoading();
				resolve(withStatus ? { response, httpStatus: jqXHR.status } : response);
			},
			error: function(jqXHR, textStatus, errorThrown) {
				console.error("error on ajax post", errorThrown);
				let err = {
					"status": textStatus,
					"error": errorThrown,
				};
				if(withStatus) err["httpStatus"] = jqXHR.status;
				if(jqXHR && jqXHR.responseJSON) {
					err["data"] = jqXHR.responseJSON;
				}
				hideLoading();
				console.error("error!" , err);
				reject(err);
			}
		};
		if(authorization) {
			ajaxData["beforeSend"] = (xhr) => { 
				xhr.setRequestHeader('Authorization', "Basic " + authorization);
			};
		}
		if(debug) console.info("ajaxData:", ajaxData);
		$.ajax(ajaxData);
	});
}

// a failed action (4xx/5xx, no response) shows an error toast, then rejects with ajaxError()'s object
function callAction(action, method="GET", data=null) {
	let url = getCurrentPage()+"?magrathea_subpage="+action;
	return ajax(method, url, data, null, true)
		.catch(err => {
			showRequestError(action.split("&")[0], err);
			throw err;
		});
}

function callApi(object, fn, params=null) {
	let url = getCurrentPage()+"?magrathea_api="+ucfirst(object)+"&magrathea_api_method="+ucfirst(fn);
	// API errors come with a 4xx/5xx status: callers read them from rs.success, so resolve them
	return ajax("POST", url, params)
		.catch(err => {
			if(err && err.data && err.data.success === false) return err.data;
			throw err;
		});
}

function callFeature(feature, action=null, method="GET", data=null) {
	let url = getCurrentPage()+"?magrathea_feature="+feature;
	if (action) {
		url += "&magrathea_feature_action=" + action;
	}
	return ajax(method, url, data);
}

function toggleCol(el, col) {
	let cardBody = $(el).parents().eq(2);
	let rawContainer = $(cardBody).find(col);
	$(rawContainer).slideToggle("slow");
}

function getFormDataFromElement(el) {
	let form = el.closest('form')
	if(!form) return;
	let data = $(form)
		.serializeArray()
		.reduce((json, { name, value }) => {
			json[name] = value;
			return json;
		}, {});
	return data;
}

function now() {
	let n = new Date();
	return n.toISOString().replace('T', ' ');
}
