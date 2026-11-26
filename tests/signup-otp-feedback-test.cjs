const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../Applicants/js files/login.js'), 'utf8');
const otpSource = source.slice(source.indexOf('let otpCooldownTimer = null;'), source.indexOf('// ---------------------------------------------------------------- Valid ID step'));

class Element {
  constructor() {
    this.children = []; this.value = ''; this.disabled = false; this.dataset = {}; this.attributes = {};
    this._text = ''; this.rawHtml = ''; this.className = '';
    const classes = new Set();
    this.classList = { add: (...names) => names.forEach(n => classes.add(n)), remove: (...names) => names.forEach(n => classes.delete(n)), contains: n => classes.has(n) };
  }
  set textContent(value) { this._text = String(value); this.children = []; this.rawHtml = ''; }
  get textContent() { return this._text + this.children.map(c => c.textContent).join(' '); }
  set innerHTML(value) { this.rawHtml = String(value); this._text = String(value).replace(/<[^>]*>/g, ''); this.children = []; }
  get innerHTML() { return this.rawHtml; }
  setAttribute(name, value) { this.attributes[name] = value; }
  append(...nodes) { this.children.push(...nodes); }
  appendChild(node) { this.append(node); return node; }
  replaceChildren(...nodes) { this._text = ''; this.rawHtml = ''; this.children = nodes; }
  focus() { this.focused = true; }
}
class Input extends Element {}
const phoneA = '09171234567', phoneB = '09181234567';
const attemptA = '23456789-1234-4234-9234-123456789abc', attemptB = '33456789-1234-4234-9234-123456789abc';
const queued = { ok: true, json: async () => ({ success: true, sms_queued: true, sms_delivered: false, cooldown_seconds: 60, expires_in: 300, message_id: 'iSms-test' }) };

function harness(fetch) {
  let now = 1000000;
  const elements = new Map();
  ['btn-send-otp','otp-btn-text','otp-btn-icon','register-otp-note','register-otp-recipient'].forEach(id => elements.set(id, new Element()));
  ['register-phone','register-otp','signup-attempt-id'].forEach(id => elements.set(id, new Input()));
  elements.get('register-phone').value = phoneA;
  const storage = new Map(), timers = new Map(), toasts = [];
  const context = vm.createContext({
    HTMLInputElement: Input, HTMLElement: Element,
    document: { getElementById: id => elements.get(id) || null, createElement: () => new Element() },
    sessionStorage: { getItem: key => storage.get(key) || null, setItem: (key, value) => storage.set(key, value), removeItem: key => storage.delete(key) },
    localStorage: { removeItem() {} },
    crypto: { randomUUID: () => '43456789-1234-4234-9234-123456789abc' },
    Date: { now: () => now },
    setInterval: fn => { const id = timers.size + 1; timers.set(id, fn); return id; }, clearInterval: id => timers.delete(id),
    FormData: class { append() {} }, fetch,
    setSignupStep() {}, showToast: (...args) => toasts.push(args), console,
  });
  vm.runInContext(otpSource, context);
  context.initializeSignupAttempt(attemptA);
  return { app: context, elements, toasts, tick(seconds) { now += seconds * 1000; [...timers.values()].forEach(fn => fn()); } };
}

(async () => {
  const successful = harness(async () => queued);
  await successful.app.handleSendOtp();
  const note = successful.elements.get('register-otp-note');
  assert.match(note.textContent, /requested|queued/i, 'Queue acceptance must not be described as confirmed delivery.');
  assert.doesNotMatch(note.textContent, /sent to your phone/i);
  assert.match(successful.elements.get('register-otp-recipient').textContent.replace(/\s/g,''), /09171234567/, 'The exact destination must be shown before and after requesting a code.');
  successful.elements.get('register-otp').value = '123456';
  successful.tick(61);
  assert.equal(successful.elements.get('btn-send-otp').disabled, false);
  assert.doesNotMatch(note.textContent, /expired/i, 'Resend readiness does not mean the five-minute code expired.');
  assert.equal(successful.elements.get('register-otp').value, '123456');
  successful.app.initializeSignupAttempt();
  assert.equal(successful.elements.get('signup-attempt-id').value, attemptA, 'Reloading the form must retain this tab\'s signup attempt.');

  const rejected = harness(async () => ({ ok: false, json: async () => ({ success: false, message: '<img src=x onerror=alert(1)>Provider unavailable' }) }));
  await rejected.app.handleSendOtp();
  assert.equal(rejected.elements.get('btn-send-otp').disabled, false);
  assert.equal(rejected.elements.get('register-otp-note').rawHtml.includes('<img'), false, 'Provider errors must be rendered as text.');
  assert.match(rejected.elements.get('register-otp-note').textContent, /Provider unavailable/);

  const uncertain = harness(async () => ({ ok: false, json: async () => ({ success: false, error: 'sms_unconfirmed', remaining_seconds: 60, message: 'If an SMS arrives, you can use that code.' }) }));
  await uncertain.app.handleSendOtp();
  assert.equal(uncertain.elements.get('btn-send-otp').disabled, true, 'An uncertain send must not allow immediate duplicate requests.');
  assert.match(uncertain.elements.get('register-otp-note').textContent, /If an SMS arrives/i);

  const blockedStorage = harness(async () => queued);
  vm.runInContext("sessionStorage.setItem = () => { throw new Error('Storage blocked'); }; sessionStorage.getItem = () => { throw new Error('Storage blocked'); }; sessionStorage.removeItem = () => { throw new Error('Storage blocked'); };", blockedStorage.app);
  await blockedStorage.app.handleSendOtp();
  assert.equal(blockedStorage.elements.get('btn-send-otp').disabled, true, 'Browser storage restrictions must not turn an accepted send into failure.');

  let resolveFirst, fetchCount = 0;
  const switching = harness(() => { fetchCount++; return fetchCount === 1 ? new Promise(resolve => { resolveFirst = resolve; }) : Promise.resolve(queued); });
  const pending = switching.app.handleSendOtp();
  switching.elements.get('register-phone').value = phoneB;
  switching.app.syncOtpCooldownForCurrentPhone();
  await switching.app.handleSendOtp();
  assert.equal(fetchCount, 1, 'Changing the phone must not allow a concurrent send.');
  switching.app.initializeSignupAttempt(attemptB);
  resolveFirst(queued);
  await pending;
  assert.equal(switching.app.getOtpCooldownForAttempt(attemptB, phoneB), 0, 'An old response started a cooldown for the new signup attempt.');
  assert.ok(switching.app.getOtpCooldownForAttempt(attemptA, phoneA) > 0, 'The accepted old request lost its own cooldown.');
  assert.equal(switching.elements.get('btn-send-otp').disabled, false, 'A stale response left the new signup attempt blocked.');
  console.log('Signup OTP feedback checks passed.');
})().catch(error => { console.error(error); process.exitCode = 1; });
