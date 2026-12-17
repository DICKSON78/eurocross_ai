/* EuroCross AI: front-end translation editor for store managers. */
(function () {
	'use strict';

	var config = window.EuroCrossEditor || {};
	var strings = config.strings || {};
	var highlightClass = 'eurocross-editor-highlight';

	function plainText(value) {
		var text = String(value || '');
		if (text.indexOf('<') === -1) {
			return text.replace(/\s+/g, ' ').trim();
		}
		try {
			var doc = new DOMParser().parseFromString(text, 'text/html');
			return (doc.body.textContent || '').replace(/\s+/g, ' ').trim();
		} catch (e) {
			return text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
		}
	}

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) {
			node.className = className;
		}
		if (text !== undefined) {
			node.textContent = text;
		}
		return node;
	}

	function textNodes(panel) {
		var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
			acceptNode: function (node) {
				if (!node.nodeValue || !node.nodeValue.trim()) {
					return NodeFilter.FILTER_REJECT;
				}
				var parent = node.parentElement;
				if (!parent || panel.contains(parent) || /^(SCRIPT|STYLE|NOSCRIPT|TEXTAREA)$/.test(parent.tagName)) {
					return NodeFilter.FILTER_REJECT;
				}
				return NodeFilter.FILTER_ACCEPT;
			}
		});
		var nodes = [];
		while (walker.nextNode()) {
			nodes.push(walker.currentNode);
		}
		return nodes;
	}

	function findElements(translation, panel) {
		var needle = plainText(translation);
		if (needle.length < 2) {
			return [];
		}
		var matches = [];
		var probe = needle.length > 60 ? needle.slice(0, 60) : needle;
		textNodes(panel).forEach(function (node) {
			var value = node.nodeValue.replace(/\s+/g, ' ').trim();
			if (value === needle || (needle.length > 20 && value.indexOf(probe) === 0)) {
				var target = node.parentElement;
				if (matches.indexOf(target) === -1) {
					matches.push(target);
				}
			}
		});
		return matches;
	}

	function clearHighlights() {
		var marked = document.querySelectorAll('.' + highlightClass);
		for (var i = 0; i < marked.length; i++) {
			marked[i].classList.remove(highlightClass);
		}
	}

	function replaceOnPage(oldValue, newValue, panel) {
		var oldText = plainText(oldValue);
		var newText = plainText(newValue);
		if (!oldText || oldText === newText) {
			return;
		}
		textNodes(panel).forEach(function (node) {
			if (node.nodeValue.replace(/\s+/g, ' ').trim() === oldText) {
				node.nodeValue = node.nodeValue.replace(node.nodeValue.trim(), newText);
			}
		});
	}

	function save(item, translation) {
		return fetch(config.restUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: {
				'Content-Type': 'application/json',
				'X-WP-Nonce': config.nonce
			},
			body: JSON.stringify({
				source_text: item.source,
				translation: translation,
				source_locale: item.sourceLocale,
				locale: item.locale
			})
		}).then(function (response) {
			return response.json().then(function (body) {
				if (!response.ok || !body || !body.success) {
					throw new Error((body && body.message) || strings.error);
				}
				return body;
			});
		});
	}

	function buildRow(item, panel) {
		var row = el('li', 'eurocross-editor-row');
		row.tabIndex = -1;

		var head = el('div', 'eurocross-editor-row-head');
		var source = el('p', 'eurocross-editor-source', plainText(item.source));
		var badge = el('span', 'eurocross-editor-badge', strings.edited || 'Edited');
		badge.hidden = !item.edited;
		head.appendChild(source);
		head.appendChild(badge);

		var field = el('textarea', 'eurocross-editor-field');
		field.value = item.translation;
		field.rows = Math.min(8, Math.max(2, Math.ceil(item.translation.length / 45)));
		field.setAttribute('aria-label', plainText(item.source).slice(0, 80));

		var actions = el('div', 'eurocross-editor-actions');
		var status = el('span', 'eurocross-editor-status');
		status.setAttribute('aria-live', 'polite');
		var reset = el('button', 'eurocross-editor-link', strings.reset || 'Use AI translation');
		reset.type = 'button';
		reset.hidden = !item.edited;
		var button = el('button', 'eurocross-editor-save', strings.save || 'Save');
		button.type = 'button';
		actions.appendChild(status);
		actions.appendChild(reset);
		actions.appendChild(button);

		function submit(value) {
			var previous = item.translation;
			button.disabled = true;
			reset.disabled = true;
			status.textContent = strings.saving || 'Saving…';
			save(item, value).then(function (body) {
				item.edited = !!body.edited;
				item.translation = body.translation !== null && body.translation !== undefined ? body.translation : previous;
				if (body.edited) {
					replaceOnPage(previous, item.translation, panel);
					field.value = item.translation;
					status.textContent = strings.saved || 'Saved';
				} else {
					status.textContent = strings.reload || body.message;
				}
				badge.hidden = !item.edited;
				reset.hidden = !item.edited;
			}).catch(function (error) {
				status.textContent = error.message || strings.error;
			}).then(function () {
				button.disabled = false;
				reset.disabled = false;
			});
		}

		button.addEventListener('click', function () {
			submit(field.value);
		});
		reset.addEventListener('click', function () {
			submit('');
		});

		function highlight(scroll) {
			clearHighlights();
			var matches = findElements(item.translation, panel);
			matches.forEach(function (match) {
				match.classList.add(highlightClass);
			});
			if (scroll && matches[0] && matches[0].scrollIntoView) {
				matches[0].scrollIntoView({ behavior: 'smooth', block: 'center' });
			}
		}

		row.addEventListener('mouseenter', function () {
			highlight(false);
		});
		row.addEventListener('mouseleave', clearHighlights);
		field.addEventListener('focus', function () {
			highlight(true);
		});

		row.appendChild(head);
		row.appendChild(field);
		row.appendChild(actions);
		row.dataset.search = (plainText(item.source) + ' ' + plainText(item.translation)).toLowerCase();

		return row;
	}

	function init() {
		var dataNode = document.getElementById('eurocross-editor-data');
		var panel = document.getElementById('eurocross-editor');
		if (!dataNode || !panel || !config.restUrl) {
			return;
		}

		var data;
		try {
			data = JSON.parse(dataNode.textContent || '{}');
		} catch (e) {
			return;
		}
		var items = Array.isArray(data.items) ? data.items : [];

		var header = el('div', 'eurocross-editor-header');
		var title = el('strong', 'eurocross-editor-title', (strings.title || 'Edit translations') + ' (' + items.length + ')');
		var toggle = el('button', 'eurocross-editor-toggle', '–');
		toggle.type = 'button';
		toggle.setAttribute('aria-expanded', 'true');
		var close = el('a', 'eurocross-editor-close', '×');
		close.href = data.closeUrl || window.location.pathname;
		close.setAttribute('aria-label', strings.close || 'Close editor');
		header.appendChild(title);
		header.appendChild(toggle);
		header.appendChild(close);

		var body = el('div', 'eurocross-editor-body');
		var search = el('input', 'eurocross-editor-search');
		search.type = 'search';
		search.placeholder = strings.search || 'Search this page…';
		var list = el('ul', 'eurocross-editor-list');

		if (!items.length) {
			body.appendChild(el('p', 'eurocross-editor-empty', strings.empty || ''));
		}

		items.forEach(function (item) {
			list.appendChild(buildRow(item, panel));
		});

		search.addEventListener('input', function () {
			var query = search.value.toLowerCase().trim();
			var rows = list.children;
			for (var i = 0; i < rows.length; i++) {
				rows[i].hidden = query !== '' && rows[i].dataset.search.indexOf(query) === -1;
			}
		});

		toggle.addEventListener('click', function () {
			var collapsed = panel.classList.toggle('is-collapsed');
			toggle.textContent = collapsed ? '+' : '–';
			toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
		});

		if (items.length) {
			body.appendChild(search);
		}
		body.appendChild(list);
		panel.appendChild(header);
		panel.appendChild(body);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
