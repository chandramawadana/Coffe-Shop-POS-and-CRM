export function escapeHtml(str) {
  if (str === null || str === undefined) return '';
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#39;');
}

export function isDemoLoginAllowed(loc = typeof location !== 'undefined' ? location : null) {
  if (!loc) return false;
  const proto = String(loc.protocol || '');
  const host = String(loc.hostname || '').toLowerCase();
  if (proto === 'file:') return true;
  if (host === 'localhost' || host === '127.0.0.1' || host === '::1') return true;
  return false;
}

export function isTableOccupiedExact(tableNumber, openTabs = []) {
  if (!Array.isArray(openTabs) || openTabs.length === 0) return false;
  const numStr = String(tableNumber ?? '').trim().toLowerCase();
  if (!numStr) return false;
  const escaped = numStr.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const pattern = new RegExp(`(?:^|\\b|meja\\s+)${escaped}(?:\\b|$)`, 'i');
  return openTabs.some(tab => {
    const tabTable = String(tab?.table || tab?.customer || '').trim();
    return pattern.test(tabTable);
  });
}

export function computeBillingSummary({
  items = [],
  channel = 'DINE_IN',
  discountCode = 'NONE',
  customDiscount = 0,
  applyServiceFee = true,
  applyPpn = false,
  fixedServiceFee = 1000,
  ppnRate = 0.10,
}) {
  const rawSubtotal = items.reduce((s, it) => s + (Number(it.unitPrice) || 0) * (Number(it.qty) || 1), 0);
  const totalCogs = items.reduce((s, it) => s + (Number(it.cogs) || 0) * (Number(it.qty) || 1), 0);

  let discount = 0;
  if (discountCode === 'MEMBER_10') discount = Math.round(rawSubtotal * 0.10);
  else if (discountCode === 'VOUCHER_5K') discount = Math.min(rawSubtotal, 5000);
  else if (discountCode === 'VOUCHER_10K') discount = Math.min(rawSubtotal, 10000);
  else if (discountCode === 'CUSTOM') discount = Math.min(rawSubtotal, Math.max(0, Number(customDiscount) || 0));

  const afterDiscount = Math.max(0, rawSubtotal - discount);
  const serviceFee = items.length > 0 && applyServiceFee ? fixedServiceFee : 0;
  const isOnline = ['GOFOOD', 'GRAB', 'SHOPEE'].includes(channel);
  const platformFee = isOnline ? Math.round(afterDiscount * 0.20) : 0;
  const ppn = applyPpn ? Math.round((afterDiscount + serviceFee) * ppnRate) : 0;
  const total = afterDiscount + serviceFee + platformFee + ppn;

  return {
    rawSubtotal,
    discount,
    afterDiscount,
    serviceFee,
    platformFee,
    ppn,
    total,
    totalCogs,
    grossProfit: total - totalCogs,
  };
}

export function hasRoleAccess(user, requiredRoles = []) {
  if (!user) return false;
  const roles = Array.isArray(user.roles)
    ? user.roles
    : String(user.role || '').split(',').map(s => s.trim()).filter(Boolean);
  return roles.some(r => requiredRoles.includes(r));
}
