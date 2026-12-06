'use strict';

(() => {
	function start() {
		const config = window.context?.extensions?.adaptiveFeedOrder;
		const stream = document.getElementById('stream');
		const controls = document.getElementById('adaptive-article-controls');
		const interfaceTemplate = document.getElementById('adaptive-reading-ui');
		if (!config || !stream || !controls || !interfaceTemplate) {
			return;
		}

		document.body.append(interfaceTemplate.content.cloneNode(true));
		const dialog = document.querySelector('.adaptive-dialog');
		const notice = document.querySelector('.adaptive-notice');
		const bumpedSection = document.querySelector('.adaptive-bumped-section');
		bumpedSection.remove();
		const title = dialog.querySelector('[data-article-title]');
		const explanation = dialog.querySelector('[data-explanation]');
		const form = dialog.querySelector('[data-lower-form]');
		const closeButton = dialog.querySelector('[data-close-dialog]');
		const lowerButton = form.querySelector('button[type="submit"]');
		const phraseInput = form.elements.phrase;
		const suggestions = form.querySelector('[data-phrase-suggestions]');
		const preview = form.querySelector('[data-phrase-preview]');
		const lowerError = form.querySelector('[data-lower-error]');
		const undoButton = notice.querySelector('[data-undo]');
		const jumpButton = notice.querySelector('[data-jump]');
		const priorityLink = notice.querySelector('[data-open-priority]');
		const applyOrder = document.createElement('button');
		applyOrder.type = 'button';
		applyOrder.className = 'btn adaptive-pending';
		applyOrder.textContent = 'Apply new order';
		applyOrder.hidden = true;
		document.getElementById('nav_menu_hooks')?.append(applyOrder);
		const bumps = new Set(config.bumps);
		const reloadUrl = new URL(window.location.href);
		for (const key of ['cid', 'adaptiveOrderCursor', 'ajax', 'idMax', 'rid']) {
			reloadUrl.searchParams.delete(key);
		}
		reloadUrl.hash = '';
		let undo = null;
		let orderingPending = false;
		let orderingRequest = null;
		let detailsRequest = null;
		let previewRequest = null;
		let previewTimer = 0;
		let focusedArticle = null;
		let savingPhrase = false;

		phraseInput.maxLength = config.maxPhraseLength;
		document.documentElement.classList.toggle('adaptive-ranked', Boolean(config.token));
		if (config.priority) {
			const heading = stream.querySelector('h1.title_hidden');
			if (heading) {
				heading.textContent = 'Priority';
			}
			document.querySelector('#sidebar > .all')?.classList.remove('active');
			document.querySelector('.adaptive-mix')?.addEventListener('keydown', (event) => {
				if (event.key === ' ') {
					event.preventDefault();
					event.currentTarget.click();
				}
			});
			for (const search of document.querySelectorAll('form[method="get"] input[name="search"]')) {
				for (const name of config.mix ? ['afoPriority', 'afoMix'] : ['afoPriority']) {
					const input = document.createElement('input');
					input.type = 'hidden';
					input.name = name;
					input.value = '1';
					search.form?.append(input);
				}
			}
		}

		function setBumpState(article, button) {
			const bumped = bumps.has(article.dataset.entry);
			button.title = bumped ? 'Remove bump' : (config.token ? 'Bump to top' : 'Bump in Priority');
			button.setAttribute('aria-label', button.title);
			button.setAttribute('aria-pressed', String(bumped));
			button.querySelector('[data-bump-label]').textContent = bumped ? 'Bumped' : 'Bump';
		}

		function addControls() {
			for (const article of stream.querySelectorAll(':scope > .flux[data-entry]')) {
				const toolbar = article.querySelector(':scope > .flux_header, :scope > article > .content > header > .article-header-topline');
				if (!toolbar || toolbar.querySelector('.adaptive-row-actions')) {
					continue;
				}
				const actions = document.createElement(toolbar.localName === 'ul' ? 'li' : 'div');
				actions.className = 'item adaptive-row-actions';
				actions.append(controls.content.cloneNode(true));
				const bump = actions.querySelector('[data-article-bump]');
				setBumpState(article, bump);
				actions.addEventListener('click', (event) => {
					const button = event.target.closest('button');
					if (!button) {
						return;
					}
					event.stopPropagation();
					if (button === bump) {
						void toggleBump(article, button);
					} else {
						void openDetails(article);
					}
				});
				toolbar.append(actions);
			}
			showBumpedSection();
		}

		function showBumpedSection() {
			const first = stream.querySelector(':scope > .flux[data-entry]');
			if (!config.token || !first || !bumps.has(first.dataset.entry)) {
				bumpedSection.remove();
				return;
			}
			bumpedSection.querySelector('[data-bumped-count]').textContent = config.bumpedCount || '';
			if (bumpedSection.nextElementSibling !== first) {
				first.before(bumpedSection);
			}
		}

		async function request(url, options) {
			const response = await fetch(url, options);
			if (!response.headers.get('Content-Type')?.includes('application/json')) {
				throw new Error('FreshRSS did not return priority feedback. Refresh the page and try again.');
			}
			const data = await response.json();
			if (!response.ok) {
				throw new Error(data.error || 'The priority action failed. Try again.');
			}
			return data;
		}

		function changeFeedback(data) {
			return request(config.feedback, {
				method: 'POST',
				body: new URLSearchParams({_csrf: window.context.csrf, ...data}),
			});
		}

		function showNotice(message, options = {}) {
			undo = options.undo ?? null;
			undoButton.hidden = !undo;
			jumpButton.hidden = !orderingPending;
			priorityLink.hidden = !options.priority;
			if (options.priority) {
				const url = new URL(config.priorityUrl, window.location.href);
				if (options.read) {
					url.searchParams.set('state', '3');
				}
				priorityLink.href = url.href;
			}
			notice.hidden = false;
			notice.classList.toggle('adaptive-notice-error', Boolean(options.error));
			notice.querySelector('[data-notice-text]').textContent = message;
		}

		function finishChange(message, options = {}) {
			if (config.token) {
				orderingPending = true;
				applyOrder.hidden = false;
				if (canRefreshHere()) {
					void refreshRanking(false);
				}
			}
			showNotice(message, options);
		}

		function canRefreshHere() {
			return window.scrollY < 120 && !stream.querySelector(':scope > .flux.active');
		}

		async function refreshRanking(jump) {
			if (!orderingPending || stream.querySelector('#load_more.loading')) {
				return;
			}
			orderingRequest?.abort();
			const pending = new AbortController();
			orderingRequest = pending;
			applyOrder.disabled = true;
			jumpButton.disabled = true;
			try {
				const url = new URL(reloadUrl.href);
				url.searchParams.set('ajax', '1');
				const response = await fetch(url, {signal: pending.signal});
				const token = response.headers.get('X-Adaptive-Order-Token');
				const html = new DOMParser().parseFromString(await response.text(), 'text/html');
				const fresh = html.getElementById('stream');
				if (!response.ok || !fresh || !token) {
					throw new Error('The saved order could not be refreshed. Try again.');
				}
				if (pending.signal.aborted || (!jump && !canRefreshHere()) || stream.querySelector('#load_more.loading')) {
					return;
				}

				for (const node of stream.querySelectorAll(':scope > .flux, :scope > .transition, :scope > .stream-footer, :scope > .prompt')) {
					node.remove();
				}
				for (const node of fresh.querySelectorAll(':scope > .flux, :scope > .transition, :scope > .stream-footer, :scope > .prompt')) {
					stream.append(document.adoptNode(node));
				}
				config.token = token;
				config.bumpedCount = Number(response.headers.get('X-Adaptive-Order-Bumped'));
				orderingPending = false;
				applyOrder.hidden = true;
				jumpButton.hidden = true;
				window.enforce_referrer_allowlist?.(stream);
				for (const button of stream.querySelectorAll('.stream-footer button.confirm')) {
					button.disabled = false;
				}
				window.toggle_bigMarkAsRead_button?.();
				window.init_load_more?.(stream);
				addControls();
				if (jump) {
					window.scrollTo(0, 0);
					const first = stream.querySelector(':scope > .flux [data-article-bump]');
					first?.focus({preventScroll: true});
				}
			} catch (error) {
				if (!pending.signal.aborted) {
					showNotice(error.message, {undo, error: true});
				}
			} finally {
				if (orderingRequest === pending) {
					applyOrder.disabled = false;
					jumpButton.disabled = false;
				}
			}
		}

		async function toggleBump(article, button) {
			const id = article.dataset.entry;
			const adding = !bumps.has(id);
			button.disabled = true;
			try {
				const result = await changeFeedback({id, operation: adding ? 'bump' : 'unbump'});
				if (adding) {
					bumps.add(id);
				} else {
					bumps.delete(id);
				}
				setBumpState(article, button);
				const message = adding ? (config.token ? 'Bump saved.' : 'Bumped in Priority.') : 'Bump removed.';
				finishChange(message, {
					undo: adding && result.changed ? {id, operation: 'unbump'} : null,
					priority: adding && !config.token,
					read: !article.classList.contains('not_read'),
				});
			} catch (error) {
				showNotice(error.message, {error: true});
			} finally {
				button.disabled = false;
			}
		}

		function describeRank(data) {
			const summary = document.createElement('p');
			const messages = {
				bumped: 'You bumped this article. Bumps appear ahead of keyword-ranked articles.',
				older: 'This article is outside the ranked window. Older articles follow in date-received order.',
				expired: 'This ranked list has expired. Reload it to see the ranking reasons.',
				native: bumps.has(focusedArticle?.dataset.entry)
					? 'You bumped this article in Priority. This stream still uses the current FreshRSS order.'
					: 'This stream uses the current FreshRSS order.',
			};
			const text = messages[data.rank] ?? (data.reasons.length ? '' : 'No rules matched. Ties follow date received.');
			if (text) {
				summary.textContent = text;
				explanation.append(summary);
			}
			if (data.mixed) {
				const mixed = document.createElement('p');
				mixed.textContent = 'Mix sources adjusted this position to show more publishers near the top.';
				explanation.append(mixed);
			}
			if (data.reasons.length) {
				const reasons = document.createElement('ul');
				for (const reason of data.reasons) {
					const line = document.createElement('li');
					const match = document.createElement('mark');
					match.textContent = reason.phrase;
					if (reason.kind === 'star') {
						line.append(match, ' repeats in titles you starred.');
					} else {
						const effect = reason.kind === 'boost' ? 'Raised' : 'Lowered';
						line.append(effect + ' by ', match, ` in the ${reason.source}.`);
						if (reason.editUrl) {
							const edit = document.createElement('a');
							edit.href = reason.editUrl;
							edit.textContent = 'Edit rule';
							edit.setAttribute('aria-label', 'Edit rule for ' + reason.phrase);
							line.append(' ', edit);
						}
					}
					reasons.append(line);
				}
				explanation.append(reasons);
			}
		}

		function previewPhrase() {
			window.clearTimeout(previewTimer);
			previewRequest?.abort();
			preview.replaceChildren();
			const article = focusedArticle;
			const phrase = phraseInput.value.trim();
			if (!article || !phrase) {
				return;
			}
			previewTimer = window.setTimeout(async () => {
				const pending = new AbortController();
				previewRequest = pending;
				preview.textContent = 'Checking recent articles…';
				try {
					const url = new URL(config.preview, window.location.href);
					url.search = new URLSearchParams({
						...Object.fromEntries(url.searchParams), id: article.dataset.entry, phrase, scope: form.elements.scope.value,
					}).toString();
					const data = await request(url, {signal: pending.signal});
					if (pending.signal.aborted) {
						return;
					}
					preview.textContent = `${data.matches} of ${data.checked} other recent articles match.`;
					if (data.examples.length) {
						const list = document.createElement('ul');
						for (const example of data.examples) {
							const item = document.createElement('li');
							item.textContent = example;
							list.append(item);
						}
						preview.append(list);
					}
				} catch (error) {
					if (!pending.signal.aborted) {
						preview.textContent = error.message;
					}
				}
			}, 350);
		}

		async function openDetails(article) {
			focusedArticle = article;
			form.reset();
			lowerButton.disabled = true;
			lowerError.hidden = true;
			suggestions.replaceChildren();
			preview.replaceChildren();
			explanation.textContent = 'Loading ranking…';
			title.textContent = article.querySelector('.item-element.title, h1.title')?.textContent.trim() ?? '';
			dialog.showModal();
			const pending = new AbortController();
			detailsRequest = pending;
			const url = new URL(config.details, window.location.href);
			url.searchParams.set('id', article.dataset.entry);
			if (config.token) {
				url.searchParams.set('ranking', config.token);
			}
			try {
				const data = await request(url, {signal: pending.signal});
				if (pending.signal.aborted) {
					return;
				}
				title.textContent = data.title;
				explanation.replaceChildren();
				describeRank(data);
				for (const phrase of data.suggestions) {
					const button = document.createElement('button');
					button.type = 'button';
					button.className = 'adaptive-phrase';
					button.textContent = phrase;
					button.addEventListener('click', () => {
						phraseInput.value = phrase;
						phraseInput.focus();
						previewPhrase();
					});
					suggestions.append(button);
				}
				lowerButton.disabled = false;
			} catch (error) {
				if (!pending.signal.aborted) {
					explanation.textContent = error.message;
				}
			}
		}

		phraseInput.addEventListener('input', previewPhrase);
		form.elements.scope.addEventListener('change', previewPhrase);
		form.addEventListener('submit', async (event) => {
			event.preventDefault();
			const article = focusedArticle;
			if (!article || lowerButton.disabled) {
				return;
			}
			lowerError.hidden = true;
			lowerButton.disabled = true;
			closeButton.disabled = true;
			savingPhrase = true;
			try {
				const result = await changeFeedback({
					id: article.dataset.entry, operation: 'lower', phrase: phraseInput.value, scope: form.elements.scope.value,
				});
				dialog.close();
				const scope = result.feed ? 'in this feed' : 'across feeds';
				finishChange(result.changed ? `Lowered “${result.value}” ${scope}.` : `“${result.value}” is already lowered ${scope}.`, {
					undo: result.changed ? {operation: 'restore', phrase: result.value, feed: result.feed} : null,
				});
			} catch (error) {
				lowerError.textContent = error.message;
				lowerError.hidden = false;
			} finally {
				savingPhrase = false;
				closeButton.disabled = false;
				lowerButton.disabled = false;
			}
		});
		closeButton.addEventListener('click', () => dialog.close());
		dialog.addEventListener('cancel', (event) => {
			if (savingPhrase) {
				event.preventDefault();
			}
		});
		dialog.addEventListener('close', () => {
			detailsRequest?.abort();
			previewRequest?.abort();
			window.clearTimeout(previewTimer);
			focusedArticle = null;
		});
		notice.querySelector('[data-dismiss]').addEventListener('click', () => {
			notice.hidden = true;
		});
		undoButton.addEventListener('click', async () => {
			const action = undo;
			undoButton.disabled = true;
			try {
				await changeFeedback(action);
				if (action.id) {
					bumps.delete(action.id);
					const article = document.getElementById(`flux_${action.id}`);
					const button = article?.querySelector('[data-article-bump]');
					if (button) {
						setBumpState(article, button);
					}
				}
				finishChange(action.id ? 'Bump removed.' : 'Phrase restored.');
			} catch (error) {
				showNotice(error.message, {undo: action, error: true});
			} finally {
				undoButton.disabled = false;
			}
		});
		jumpButton.addEventListener('click', () => void refreshRanking(true));
		applyOrder.addEventListener('click', () => void refreshRanking(true));
		bumpedSection.querySelector('[data-read-next]').addEventListener('click', () => {
			const first = stream.querySelector(':scope > .flux[data-entry]');
			if (first && bumps.has(first.dataset.entry)) {
				window.toggleContent?.(first, stream.querySelector(':scope > .flux.active'), false);
			}
		});

		addControls();
		document.body.addEventListener('freshrss:load-more', addControls);
	}

	if (window.context) {
		start();
	} else {
		document.addEventListener('freshrss:globalContextLoaded', start, {once: true});
	}
})();
