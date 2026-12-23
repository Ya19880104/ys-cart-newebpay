(function () {
	'use strict';

	var POPUP_NAME = 'ys_ec_newebpay_store_map';
	var FAILED = '目前無法開啟門市地圖，請改用其他送貨方式，或稍後再試。';

	function post(endpoint, data) {
		if (window.YsEcApi && typeof window.YsEcApi.post === 'function') {
			return window.YsEcApi.post(endpoint, data);
		}

		var base = (window.ysEcStoreSelectorConfig && window.ysEcStoreSelectorConfig.restUrl) || '/wp-json/ys-ecommerce-headless/v1';
		return fetch(base.replace(/\/$/, '') + endpoint, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify(data || {})
		}).then(function (res) { return res.json(); });
	}

	function resolveCartScope() {
		var scope = '';
		try {
			scope = new URLSearchParams(window.location.search).get('cart_scope') || '';
		} catch (e) {}

		scope = String(scope || 'default').toLowerCase().replace(/[^a-z0-9_]/g, '');
		return scope || 'default';
	}

	// 按下當下就開小視窗：伺服器要先問過藍新，等回來才開會被瀏覽器當成自動彈出的視窗擋下。
	// 有些 App 內建瀏覽器的 window.open 會回目前這一頁，那時不寫字也不關。
	function openPopup() {
		var popup = null;
		try {
			popup = window.open('', POPUP_NAME, 'width=1100,height=760,scrollbars=yes,resizable=yes');
			if (!popup || popup === window) {
				return null;
			}
			popup.document.title = '開啟門市地圖中…';
			popup.document.body.textContent = '開啟門市地圖中…';
		} catch (e) {}
		return popup;
	}

	function closePopup(popup) {
		try {
			if (popup) {
				popup.close();
			}
		} catch (e) {}
	}

	// 頁內通知，與 YS CART 選門市的通知同一個樣式；再按一次時先清掉舊的那句。
	function notify(btn, message) {
		var host = btn.parentNode;
		var notice = host && host.querySelector('.ys-ec-store-selector-notice');
		if (host && !notice && message) {
			notice = document.createElement('p');
			notice.className = 'ys-ec-store-selector-notice';
			notice.setAttribute('role', 'alert');
			host.insertBefore(notice, btn.nextSibling);
		}
		if (notice) {
			notice.textContent = message;
			notice.hidden = !message;
		}
		if (message && window.ysEcCartApi && typeof window.ysEcCartApi.showToast === 'function') {
			window.ysEcCartApi.showToast(message, 'error');
		}
	}

	function openMapViaForm(actionUrl, fields) {
		var form = document.createElement('form');
		form.method = 'POST';
		form.action = actionUrl;
		form.target = POPUP_NAME;
		form.style.display = 'none';

		Object.keys(fields || {}).forEach(function (key) {
			var input = document.createElement('input');
			input.type = 'hidden';
			input.name = key;
			input.value = fields[key];
			form.appendChild(input);
		});

		document.body.appendChild(form);
		form.submit();
		window.setTimeout(function () {
			if (form.parentNode) {
				form.parentNode.removeChild(form);
			}
		}, 1000);
	}

	function handleClick(event) {
		var btn = event.target.closest('.ys-ec-select-store-btn[data-provider="newebpay"], .ys-ec-change-store[data-provider="newebpay"]');
		if (!btn) {
			return;
		}

		event.preventDefault();
		event.stopImmediatePropagation();

		var shippingId = btn.dataset.shippingId || '';
		if (!shippingId) {
			return;
		}

		var originalHTML = btn.innerHTML;
		btn.disabled = true;
		btn.textContent = '開啟門市地圖...';
		notify(btn, '');
		var popup = openPopup();

		post('/stores/newebpay/map-url', {
			shipping_id: shippingId,
			return_url: window.location.href,
			cart_scope: resolveCartScope()
		})
			.then(function (res) {
				btn.disabled = false;
				btn.innerHTML = originalHTML;

				var data = res && (res.data || res);
				if (!data || !data.action_url || !data.fields) {
					closePopup(popup);
					notify(btn, (res && res.message) || FAILED);
					return;
				}

				openMapViaForm(data.action_url, data.fields);
			})
			.catch(function (err) {
				btn.disabled = false;
				btn.innerHTML = originalHTML;
				closePopup(popup);
				// 伺服器回的句子是一般的 Error；連線中斷等瀏覽器自己的錯誤是英文，不給顧客看。
				notify(btn, (err && err.name === 'Error' && err.message) || FAILED);
			});
	}

	document.addEventListener('click', handleClick, true);
})();
