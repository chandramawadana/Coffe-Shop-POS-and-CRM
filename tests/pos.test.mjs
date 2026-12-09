import test from 'node:test';
import assert from 'node:assert/strict';
import {
  escapeHtml,
  isDemoLoginAllowed,
  isTableOccupiedExact,
  computeBillingSummary,
  hasRoleAccess,
} from '../src/js/core-utils.mjs';

test('escapeHtml neutralizes XSS payloads', () => {
  const payload = '<img src=x onerror="alert(1)"> & \'test\'';
  const safe = escapeHtml(payload);
  assert.equal(safe, '&lt;img src=x onerror=&quot;alert(1)&quot;&gt; &amp; &#39;test&#39;');
  assert.equal(escapeHtml(null), '');
  assert.equal(escapeHtml(undefined), '');
});

test('isDemoLoginAllowed disables demo quick login on production domain', () => {
  assert.equal(isDemoLoginAllowed({ protocol: 'https:', hostname: 'warungkopiluhur.xyz' }), false);
  assert.equal(isDemoLoginAllowed({ protocol: 'http:', hostname: 'localhost' }), true);
  assert.equal(isDemoLoginAllowed({ protocol: 'http:', hostname: '127.0.0.1' }), true);
  assert.equal(isDemoLoginAllowed({ protocol: 'file:', hostname: '' }), true);
});

test('isTableOccupiedExact prevents Meja 1 from matching Meja 10/11/12', () => {
  const tabs = [{ table: 'Meja 10 - Budi' }, { table: 'Meja 12' }];
  assert.equal(isTableOccupiedExact('1', tabs), false);
  assert.equal(isTableOccupiedExact('01', tabs), false);
  assert.equal(isTableOccupiedExact('10', tabs), true);
  assert.equal(isTableOccupiedExact('12', tabs), true);
  assert.equal(isTableOccupiedExact('VIP-01', [{ table: 'VIP-01' }]), true);
});

test('computeBillingSummary calculates discounts, service fee, platform fee, and PPN accurately', () => {
  const items = [
    { unitPrice: 20000, cogs: 7000, qty: 2 },
    { unitPrice: 15000, cogs: 5000, qty: 1 },
  ];
  const res = computeBillingSummary({
    items,
    channel: 'DINE_IN',
    discountCode: 'MEMBER_10',
    applyServiceFee: true,
    applyPpn: true,
  });
  // rawSubtotal = 55000, 10% disc = 5500, afterDisc = 49500, service = 1000, ppn = 10% of 50500 = 5050
  assert.equal(res.rawSubtotal, 55000);
  assert.equal(res.discount, 5500);
  assert.equal(res.serviceFee, 1000);
  assert.equal(res.ppn, 5050);
  assert.equal(res.total, 55550);
  assert.equal(res.totalCogs, 19000);
});

test('hasRoleAccess supports single and multi-role staff', () => {
  assert.equal(hasRoleAccess({ role: 'CASHIER' }, ['CASHIER', 'SUPERADMIN']), true);
  assert.equal(hasRoleAccess({ role: 'CASHIER' }, ['SUPERADMIN']), false);
  assert.equal(hasRoleAccess({ role: 'CASHIER', roles: ['CASHIER', 'BARISTA'] }, ['BARISTA']), true);
});
