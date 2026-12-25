// 1.1.3：訂單頁按「建立物流單」時收件人姓名太長，或電話不是 10 碼（assets/js/admin/newebpay-order-shipment.js）。跑外掛真的腳本，頁面是替身。
//   N1 姓名或電話藍新不收：不開確認框、不送出，按鈕後面出現一行紅字，右下角也跳同一句；再按一次還是只有一行
//   N2 按到按鈕裡的圖示也一樣；鍵盤按下走的是同一個 click
//   N3 其他按鈕、停用的按鈕、沒有給句子的頁面照原本的走
//   N4 YS CART 沒有提供提示元件時，紅字照樣出現
// 用法：node --max-old-space-size=1024 tests/regression/v1130_shipment_name_button_behavior.mjs [腳本路徑]
import fs from 'node:fs';
import vm from 'node:vm';

const file = process.argv[2] ?? new URL('../../assets/js/admin/newebpay-order-shipment.js', import.meta.url);
const source = fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : '';
const SENTENCE = '收件人姓名超過 6 個字，藍新不收。請先改短再建立。';
let pass = 0;
let fail = 0;
const check = (ok, label, diag) => {
	ok ? pass++ : fail++;
	console.log((ok ? 'PASS ' : 'FAIL ') + label + (ok ? '' : ' ' + JSON.stringify(diag)));
};

function element(tag, id = '') {
	const node = { tag, id, children: [], parentNode: null, disabled: false, textContent: '', classes: new Set() };
	node.setAttribute = (name, value) => { node[name] = value; };
	node.classList = { add: (...names) => names.forEach((n) => node.classes.add(n)) };
	node.insertBefore = (child, before) => {
		child.parentNode = node;
		node.children.splice(before ? node.children.indexOf(before) : node.children.length, 0, child);
	};
	node.append = (child) => node.insertBefore(child, null);
	Object.defineProperty(node, 'nextSibling', { get: () => node.parentNode?.children[node.parentNode.children.indexOf(node) + 1] ?? null });
	node.closest = (selector) => { for (let n = node; n; n = n.parentNode) { if ('#' + n.id === selector) return n; } return null; };
	return node;
}

/** 一頁訂單頁：data 是外掛給頁面的資料，core 是 YS CART 的提示元件。 */
function load({ data = { refusal: SENTENCE }, core = true, id = 'ys-ec-create-shipment' } = {}) {
	const page = { toasts: [], confirms: 0 };
	const row = element('div');
	const button = element('button', id);
	const icon = element('span');
	const query = element('button', 'ys-ec-query-shipping');
	row.append(button);
	button.append(icon);
	row.append(query);
	const listeners = [];
	const document = {
		createElement: (tag) => element(tag),
		getElementById: (wanted) => row.children.find((c) => c.id === wanted) ?? null,
		addEventListener: (name, callback, capture) => { if (name === 'click') listeners.push([callback, capture]); },
	};
	const window = { document, ysNewebpayOrderShipment: data };
	if (core) {
		window.ysCartAdmin = {
			toast: (o) => page.toasts.push([o.message, o.type]),
			noticeLine: (node, tone) => { node.classes.add('ysca-notice-line'); if (tone === 'danger') node.classes.add('text-danger-emphasis'); return node; },
		};
	}
	vm.runInNewContext(source, { window, document });
	/** 瀏覽器先跑 document 的 capture，再跑按鈕自己的（YS CART 開確認框）；停用的按鈕不會有 click。 */
	page.press = (target = button) => {
		let stopped = false;
		const event = { target, preventDefault() {}, stopPropagation() { stopped = true; }, stopImmediatePropagation() { stopped = true; } };
		listeners.filter(([, capture]) => capture === true || capture?.capture === true).forEach(([callback]) => callback(event));
		if (!stopped && target.closest('#' + id) && !button.disabled) page.confirms++;
		if (!stopped) listeners.filter(([, capture]) => !(capture === true || capture?.capture === true)).forEach(([callback]) => callback(event));
	};
	page.lines = () => row.children.filter((c) => c.role === 'alert');
	return Object.assign(page, { row, button, icon, query });
}

let page = load();
page.press();
check(page.confirms === 0 && page.lines().length === 1 && page.lines()[0].textContent === SENTENCE && page.row.children.indexOf(page.lines()[0]) === 1
	&& page.lines()[0].classes.has('ysca-notice-line') && page.lines()[0].classes.has('text-danger-emphasis') && JSON.stringify(page.toasts) === JSON.stringify([[SENTENCE, 'danger']]),
	'N1 a name that is too long: nothing is asked or sent, one red line stands after the button, and the same sentence pops up', [page.confirms, page.lines().map((l) => [l.textContent, [...l.classes]]), page.toasts]);
page.press();
check(page.confirms === 0 && page.lines().length === 1 && page.toasts.length === 2 && !page.button.disabled, 'N1 pressing again keeps one line, and the button stays usable', [page.lines().length, page.toasts.length]);

page = load();
page.press(page.icon);
check(page.confirms === 0 && page.lines().length === 1, 'N2 pressing the icon inside the button is the same', [page.confirms, page.lines().length]);

page = load();
page.press(page.query);
const quiet = page.lines().length + page.toasts.length;
page.button.disabled = true;
page.press();
check(quiet === 0 && page.lines().length === 0 && page.toasts.length === 0, 'N3 other buttons and a button that is turned off are left alone', [quiet, page.lines().length]);
for (const [label, data] of [['no data', undefined], ['an empty sentence', { refusal: '' }], ['something else', { refusal: 5 }]]) {
	page = load({ data });
	if (data === undefined) page = load({ data: null });
	page.press();
	check(page.confirms === 1 && page.lines().length === 0, `N3 ${label}: the button works as before`, [page.confirms, page.lines().length]);
}

page = load({ core: false });
page.press();
check(page.confirms === 0 && page.lines().length === 1 && page.lines()[0].textContent === SENTENCE, 'N4 without the notice parts of YS CART the line still appears', page.lines().length);

console.log(`RESULT pass=${pass} fail=${fail}`);
process.exit(fail > 0 ? 1 : 0);
