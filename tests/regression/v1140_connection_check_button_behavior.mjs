// 1.1.4：藍新設定頁「測試連線」按鈕（assets/js/admin/newebpay-test-connection.js）顯示的字都是中文。跑外掛真的腳本，頁面與伺服器是替身。
//   K1 等待時寫「檢查中…」，成功與沒填好都照伺服器的句子
//   K2 伺服器沒有給句子、回應看不懂、連線中斷：同一句中文，按鈕可以再按
// 用法：node --max-old-space-size=1024 tests/regression/v1140_connection_check_button_behavior.mjs [腳本路徑]
import fs from 'node:fs';
import vm from 'node:vm';

const source = fs.readFileSync(process.argv[2] ?? new URL('../../assets/js/admin/newebpay-test-connection.js', import.meta.url), 'utf8');
const FAILED = '沒有檢查完成，請重新整理頁面再試一次。';
let pass = 0;
let fail = 0;
const check = (ok, label, diag) => {
	ok ? pass++ : fail++;
	console.log((ok ? 'PASS ' : 'FAIL ') + label + (ok ? '' : ' ' + JSON.stringify(diag)));
};

/** 按一次，回 [等待時的字, 最後的字, 按鈕能不能再按, 送出的]。 */
async function press(reply) {
	const sent = [];
	const button = { disabled: false, addEventListener: (name, callback) => { button.click = callback; } };
	const result = { textContent: '' };
	const nodes = { 'ys-newebpay-test-connection': button, 'ys-newebpay-test-result': result };
	const window = { ysNewebpayTestConnection: { endpoint: 'https://shop.example/wp-json/x', nonce: 'n1' } };
	const document = { readyState: 'complete', getElementById: (id) => nodes[id] ?? null };
	vm.runInNewContext(source, { window, document, fetch: (url, options) => { sent.push([url, options.method, options.headers['X-WP-Nonce']]); return reply(); } });
	button.click();
	const waiting = result.textContent;
	await new Promise((done) => setTimeout(done, 5));
	return [waiting, result.textContent, !button.disabled, sent];
}
const answer = (ok, data) => async () => ({ ok, json: async () => data });

for (const [label, ok, data, expected] of [
	['filled in', true, { success: true, test_mode: true, message: '商店代號、HashKey、HashIV 都填了（測試環境）。' }, '商店代號、HashKey、HashIV 都填了（測試環境）。'],
	['not filled in', false, { success: false, message: '還沒有填：HashIV。' }, '還沒有填：HashIV。'],
]) {
	const seen = await press(answer(ok, data));
	check(seen[0] === '檢查中…' && seen[1] === expected && seen[2] && JSON.stringify(seen[3]) === JSON.stringify([['https://shop.example/wp-json/x', 'POST', 'n1']]), `K1 ${label}: the sentence of the server is shown`, seen);
}
for (const [label, reply] of [
	['no sentence', answer(false, {})],
	['success without a sentence', answer(true, { success: true })],
	['nothing', answer(true, null)],
	['not JSON', async () => ({ ok: false, json: async () => { throw new SyntaxError('Unexpected token <'); } })],
	['offline', async () => { throw new TypeError('Failed to fetch'); }],
]) {
	const seen = await press(reply);
	check(seen[1] === FAILED && seen[2], `K2 ${label}: one Chinese sentence, and the button can be pressed again`, seen);
}

console.log(`RESULT pass=${pass} fail=${fail}`);
process.exit(fail > 0 ? 1 : 0);
