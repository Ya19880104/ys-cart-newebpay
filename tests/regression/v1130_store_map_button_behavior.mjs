// 1.1.3：結帳頁「選擇門市」按鈕（assets/js/newebpay-store-selector.js）。跑外掛真的腳本，頁面與回應是替身。
//   J1 按下當下就開小視窗（先寫一句中文），伺服器回了表單才把表單送進那個視窗
//   J2 伺服器說不能開：關掉小視窗，按鈕後面出現一句中文，不跳瀏覽器的警告框；再按一次先清掉舊的那句
//   J3 連線中斷：顧客看到的是同一句中文，不是英文錯誤
//   J4 App 內建瀏覽器把小視窗開在目前這一頁時，不寫掉、也不關掉結帳頁
// 用法：node --max-old-space-size=1024 tests/regression/v1130_store_map_button_behavior.mjs [腳本路徑]
import fs from 'node:fs';
import vm from 'node:vm';

const file = process.argv[2] ?? new URL('../../assets/js/newebpay-store-selector.js', import.meta.url);
const source = fs.readFileSync(file, 'utf8');
const SENTENCE = '目前無法開啟門市地圖，請改用其他送貨方式，或稍後再試。';
let pass = 0;
let fail = 0;
const check = (ok, label, diag) => {
	ok ? pass++ : fail++;
	console.log((ok ? 'PASS ' : 'FAIL ') + label + (ok ? '' : ' ' + JSON.stringify(diag)));
};

function element(tag) {
	const node = { tag, children: [], style: {}, dataset: {}, hidden: false, parentNode: null, textContent: '' };
	node.setAttribute = (name, value) => { node[name] = value; };
	node.appendChild = (child) => { child.parentNode = node; node.children.push(child); };
	node.removeChild = (child) => { node.children.splice(node.children.indexOf(child), 1); };
	node.insertBefore = (child, before) => {
		child.parentNode = node;
		node.children.splice(before ? node.children.indexOf(before) : node.children.length, 0, child);
	};
	node.querySelector = (selector) => node.children.find((c) => '.' + c.className === selector) ?? null;
	node.submit = () => { page.log.push('submit ' + node.target + ' ' + node.action + ' ' + node.children.map((c) => c.name + '=' + c.value).join('&')); };
	return node;
}

let page;
/** 一頁結帳頁：reply 是伺服器的回應（函式），same 模擬小視窗就是目前這一頁。 */
function load({ reply, same = false }) {
	page = { log: [], sent: [], toasts: [] };
	const host = element('div');
	const button = element('button');
	button.innerHTML = '選擇門市';
	button.dataset.shippingId = 'ys_ec_newebpay_ship_711_c2c';
	host.appendChild(button);
	button.closest = () => button;
	const window = {
		location: { href: 'https://shop.example/checkout/', search: '' },
		setTimeout: () => 0,
		ysEcCartApi: { showToast: (text, tone) => page.toasts.push([text, tone]) },
		YsEcApi: { post: (endpoint, data) => { page.sent.push([endpoint, data]); page.log.push('ask'); return reply(); } },
	};
	const document = { body: element('body'), createElement: element, addEventListener: (name, callback) => { page.click = callback; } };
	page.popup = { document: { title: '', body: { textContent: '' } }, close: () => page.log.push('close') };
	window.open = (url, name) => { page.log.push('open ' + name); return same ? window : page.popup; };
	window.close = () => page.log.push('close page');
	window.document = document;
	document.body.textContent = 'checkout';
	const alert = (text) => page.log.push('alert ' + text);
	vm.runInNewContext(source, { window, document, alert, URLSearchParams, fetch: () => Promise.reject(new Error('no fetch')) });
	page.document = document;
	page.host = host;
	page.button = button;
	page.press = async () => {
		page.click({ target: button, preventDefault() {}, stopImmediatePropagation() {} });
		page.pressed = page.log.slice();
		page.waiting = page.popup.document.body.textContent;
		await new Promise((done) => setImmediate(done));
		await new Promise((done) => setImmediate(done));
	};
	page.notices = () => host.children.filter((c) => c.className === 'ys-ec-store-selector-notice');
	return page;
}

const name = 'ys_ec_newebpay_store_map';
const form = { success: true, data: { action_url: 'https://ccore.newebpay.com/API/Logistic/storeMap', fields: { UID_: 'MS1', HashData_: 'AB' } } };
const refused = { success: false, message: SENTENCE, data: null };

await load({ reply: async () => form }).press();
check(page.pressed.join('|') === `open ${name}|ask` && page.waiting === '開啟門市地圖中…', 'J1 the window opens at the press, with one line of text, before the server is asked', page.pressed);
check(page.log.at(-1) === `submit ${name} https://ccore.newebpay.com/API/Logistic/storeMap UID_=MS1&HashData_=AB` && !page.log.includes('close') && page.notices().length === 0 && !page.button.disabled && page.button.innerHTML === '選擇門市', 'J1 the form goes into that window and the button is back', page.log);
check(JSON.stringify(page.sent[0]) === JSON.stringify(['/stores/newebpay/map-url', { shipping_id: 'ys_ec_newebpay_ship_711_c2c', return_url: 'https://shop.example/checkout/', cart_scope: 'default' }]), 'J1 the request is the same as before', page.sent);

for (const [label, reply] of [['the server answers no', async () => refused], ['the client throws the sentence of the server', async () => { throw new Error(SENTENCE); }]]) {
	let next = reply;
	await load({ reply: () => next() }).press();
	const seen = page.notices();
	check(page.log.includes('close') && !page.log.some((l) => /^(alert|submit)/.test(l)) && seen.length === 1 && seen[0].textContent === SENTENCE && seen[0].role === 'alert' && page.host.children.indexOf(seen[0]) === 1 && JSON.stringify(page.toasts) === JSON.stringify([[SENTENCE, 'error']]),
		`J2 ${label}: the window closes and the sentence stands after the button`, [page.log, seen.length, page.toasts]);
	next = async () => form;
	await page.press();
	check(page.notices().length === 1 && page.notices()[0].hidden === true && page.notices()[0].textContent === '', `J2 ${label}: the next press takes the old sentence away`, page.notices().map((n) => [n.hidden, n.textContent]));
}

await load({ reply: async () => { throw new TypeError('Failed to fetch'); } }).press();
check(page.notices().length === 1 && page.notices()[0].textContent === SENTENCE && page.log.includes('close') && !page.button.disabled, 'J3 when the connection breaks the customer reads the same sentence', page.notices().map((n) => n.textContent));

await load({ reply: async () => refused, same: true }).press();
check(page.document.body.textContent === 'checkout' && !page.log.includes('close page') && page.notices()[0]?.textContent === SENTENCE, 'J4 a window that is this very page is neither overwritten nor closed', page.log);

console.log(`RESULT pass=${pass} fail=${fail}`);
process.exit(fail > 0 ? 1 : 0);
