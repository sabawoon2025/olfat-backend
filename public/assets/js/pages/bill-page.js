/**
 * Professional A4 sale invoice:
 *   • global branding from GET /api/v1/settings
 *   • per-branch overrides from sale.invoice_profile
 *   • print-ready A4 + client PDF download
 *   • WhatsApp share with PDF attachment when the device supports it
 */
(function (global) {
  'use strict';

  var currentSale = null;
  var pdfLibsPromise = null;

  var billSettings = {
    businessName: 'Business Name',
    tagline: 'Sales Invoice',
    logoUrl: '',
    addressLine1: '',
    addressLine2: '',
    phone: '',
    whatsapp: '',
    email: '',
    website: '',
    taxId: '',
    invoicePrefix: 'INV',
    headerNote: '',
    footerNote: 'Thank you for your business. Please keep this bill for your records.',
    terms: 'Goods once sold are not refundable unless damaged on delivery. All disputes must be reported within 48 hours.',
    bankDetails: '',
    signatureCustomer: 'Customer signature',
    signatureAuthorized: 'Authorized signature',
    showWatermark: false,
    currencyCode: 'AFN',
    currencySymbol: '',
    currencyPosition: 'suffix'
  };

  var ONES = [
    '', 'one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine',
    'ten', 'eleven', 'twelve', 'thirteen', 'fourteen', 'fifteen', 'sixteen',
    'seventeen', 'eighteen', 'nineteen'
  ];
  var TENS = ['', '', 'twenty', 'thirty', 'forty', 'fifty', 'sixty', 'seventy', 'eighty', 'ninety'];

  function saleIdFromQuery() {
    try {
      return new URLSearchParams(global.location.search).get('id') || '';
    } catch (err) {
      return '';
    }
  }

  function billKindFromQuery() {
    try {
      var kind = String(new URLSearchParams(global.location.search).get('type') || 'sale').toLowerCase();
      return kind === 'purchase' ? 'purchase' : 'sale';
    } catch (err) {
      return 'sale';
    }
  }

  function isPurchaseBill(doc) {
    if (doc && String(doc.kind || '').toLowerCase() === 'purchase') {
      return true;
    }
    return billKindFromQuery() === 'purchase';
  }

  function money(value) {
    var n = Number(value);
    if (value == null || value === '' || isNaN(n)) {
      if (typeof value === 'string' && value.trim() !== '') {
        return value;
      }
      return '0.00';
    }
    return n.toLocaleString(undefined, {
      minimumFractionDigits: 2,
      maximumFractionDigits: 2
    });
  }

  function withCurrency(value) {
    var amount = money(value);
    var token = billSettings.currencySymbol || billSettings.currencyCode || '';
    if (!token) {
      return amount;
    }
    return billSettings.currencyPosition === 'prefix'
      ? (token + ' ' + amount)
      : (amount + ' ' + token);
  }

  function withCurrencyCode(value, code) {
    var amount = money(value);
    var currency = String(code || 'AFN').toUpperCase() === 'USD' ? 'USD' : 'AFN';
    return amount + ' ' + currency;
  }

  function textOrFallback(primary, fallback) {
    var value = (primary == null ? '' : String(primary)).trim();
    return value || fallback || '';
  }

  function setText(id, value) {
    var el = document.getElementById(id);
    if (el) {
      el.textContent = value == null ? '' : String(value);
    }
  }

  function showError(message) {
    var box = document.getElementById('bill-error');
    var root = document.getElementById('bill-root');
    if (root) {
      root.hidden = true;
    }
    if (box) {
      box.hidden = !message;
      box.textContent = message || '';
    }
  }

  function defaultLogoUrl() {
    if (global.MBMS_NAV && typeof global.MBMS_NAV.asset === 'function') {
      return global.MBMS_NAV.asset('assets/images/logo.svg');
    }
    return '../assets/images/logo.svg';
  }

  function resolveLogoUrl(url) {
    var value = textOrFallback(url, '');
    if (!value) {
      return defaultLogoUrl();
    }
    if (/^https?:\/\//i.test(value) || value.indexOf('data:') === 0) {
      return value;
    }
    if (value.charAt(0) === '/') {
      return global.location.origin + value;
    }
    if (value.indexOf('assets/') === 0 && global.MBMS_NAV && typeof global.MBMS_NAV.asset === 'function') {
      return global.MBMS_NAV.asset(value);
    }
    return value;
  }

  function twoDigits(n) {
    if (n < 20) {
      return ONES[n];
    }
    var t = Math.floor(n / 10);
    var o = n % 10;
    return TENS[t] + (o ? '-' + ONES[o] : '');
  }

  function chunkToWords(n) {
    var words = [];
    var hundreds = Math.floor(n / 100);
    var rest = n % 100;
    if (hundreds) {
      words.push(ONES[hundreds] + ' hundred');
    }
    if (rest) {
      words.push(twoDigits(rest));
    }
    return words.join(' ');
  }

  function amountInWords(value) {
    var n = Number(value);
    if (!Number.isFinite(n)) {
      return '—';
    }
    var negative = n < 0;
    n = Math.abs(n);
    var whole = Math.floor(n + 1e-9);
    var cents = Math.round((n - whole) * 100);
    if (whole === 0 && cents === 0) {
      return 'Zero only';
    }

    var parts = [];
    var billions = Math.floor(whole / 1000000000);
    var millions = Math.floor((whole % 1000000000) / 1000000);
    var thousands = Math.floor((whole % 1000000) / 1000);
    var remainder = whole % 1000;

    if (billions) {
      parts.push(chunkToWords(billions) + ' billion');
    }
    if (millions) {
      parts.push(chunkToWords(millions) + ' million');
    }
    if (thousands) {
      parts.push(chunkToWords(thousands) + ' thousand');
    }
    if (remainder || !parts.length) {
      parts.push(chunkToWords(remainder) || 'zero');
    }

    var currency = billSettings.currencyCode || 'AFN';
    var text = parts.join(' ') + ' ' + currency;
    if (cents > 0) {
      text += ' and ' + twoDigits(cents) + ' cents';
    }
    text += ' only';
    if (negative) {
      text = 'Minus ' + text;
    }
    return text.charAt(0).toUpperCase() + text.slice(1);
  }

  function invoiceNumber(sale) {
    var ref = textOrFallback(sale.reference_no, '');
    if (ref) {
      return ref;
    }

    var prefix = textOrFallback(billSettings.invoicePrefix, 'INV').replace(/[^A-Za-z0-9]+/g, '').toUpperCase() || 'INV';
    var year = '';
    if (sale.date) {
      year = String(sale.date).slice(0, 4);
    } else if (sale.sold_at) {
      year = String(sale.sold_at).slice(0, 4);
    }
    if (!/^\d{4}$/.test(year)) {
      year = String(new Date().getFullYear());
    }
    var sequence = String(sale.id || 0);
    while (sequence.length < 4) {
      sequence = '0' + sequence;
    }
    return prefix + '-' + year + '-' + sequence;
  }

  function paymentLabel(sale, status) {
    var type = String(sale.payment_type || '').toLowerCase();
    if (type === 'cash') {
      return 'Cash';
    }
    if (type === 'credit') {
      return 'Credit';
    }
    if (type === 'mixed' || type === 'partial') {
      return 'Partial / Mixed';
    }
    return status.label;
  }

  function paymentStatus(sale) {
    var remaining = Number(sale.remaining_raw != null ? sale.remaining_raw : sale.remaining || 0);
    var paid = Number(sale.paid_raw != null ? sale.paid_raw : sale.paid || 0);
    if (remaining <= 0.0001) {
      return { label: 'Paid', className: 'is-paid' };
    }
    if (paid <= 0.0001) {
      return { label: 'Unpaid', className: 'is-credit' };
    }
    return { label: 'Partial', className: 'is-mixed' };
  }

  function applyLocationProfile(profile) {
    if (!profile || typeof profile !== 'object') {
      return;
    }
    billSettings.businessName = textOrFallback(profile.legal_name, billSettings.businessName);
    billSettings.tagline = textOrFallback(profile.tagline, billSettings.tagline);
    billSettings.logoUrl = textOrFallback(profile.logo_url, billSettings.logoUrl);
    billSettings.addressLine1 = textOrFallback(profile.address_line1, billSettings.addressLine1);
    billSettings.addressLine2 = textOrFallback(profile.address_line2, billSettings.addressLine2);
    billSettings.phone = textOrFallback(profile.phone, billSettings.phone);
    billSettings.whatsapp = textOrFallback(profile.whatsapp, billSettings.whatsapp);
    billSettings.email = textOrFallback(profile.email, billSettings.email);
    billSettings.website = textOrFallback(profile.website, billSettings.website);
    billSettings.taxId = textOrFallback(profile.tax_id, billSettings.taxId);
    billSettings.headerNote = textOrFallback(profile.header_note, billSettings.headerNote);
    billSettings.footerNote = textOrFallback(profile.footer_note, billSettings.footerNote);
    billSettings.terms = textOrFallback(profile.terms, billSettings.terms);
    billSettings.bankDetails = textOrFallback(profile.bank_details, billSettings.bankDetails);
    billSettings.signatureCustomer = textOrFallback(
      profile.signature_customer_label,
      billSettings.signatureCustomer
    );
    billSettings.signatureAuthorized = textOrFallback(
      profile.signature_authorized_label,
      billSettings.signatureAuthorized
    );
  }

  function loadSettings() {
    if (!global.MBMS_API || typeof global.MBMS_API.get !== 'function') {
      return Promise.resolve();
    }

    return global.MBMS_API.get('settings').then(function (response) {
      var rows = global.MBMS_UTILS.unwrap(response.data) || response.data || [];
      if (!Array.isArray(rows) && rows && Array.isArray(rows.data)) {
        rows = rows.data;
      }
      if (!Array.isArray(rows)) {
        return;
      }

      var map = {};
      rows.forEach(function (row) {
        if (row && row.key != null) {
          map[row.key] = row.value;
        }
      });

      billSettings.businessName = textOrFallback(
        map['business.legal_name'],
        textOrFallback(map['app.name'], billSettings.businessName)
      );
      billSettings.tagline = textOrFallback(map['business.tagline'], billSettings.tagline);
      billSettings.logoUrl = textOrFallback(map['business.logo_url'], '');
      billSettings.addressLine1 = textOrFallback(
        map['business.address_line1'],
        textOrFallback(map['bill.address'], '')
      );
      billSettings.addressLine2 = textOrFallback(map['business.address_line2'], '');
      billSettings.phone = textOrFallback(
        map['business.phone'],
        textOrFallback(map['bill.phone'], '')
      );
      billSettings.whatsapp = textOrFallback(map['business.whatsapp'], '');
      billSettings.email = textOrFallback(map['business.email'], '');
      billSettings.website = textOrFallback(map['business.website'], '');
      billSettings.taxId = textOrFallback(map['business.tax_id'], '');
      billSettings.invoicePrefix = textOrFallback(map['invoice.prefix'], billSettings.invoicePrefix);
      billSettings.headerNote = textOrFallback(map['invoice.header_note'], '');
      billSettings.footerNote = textOrFallback(
        map['invoice.footer_note'],
        textOrFallback(map['bill.footer_note'], billSettings.footerNote)
      );
      billSettings.terms = textOrFallback(map['invoice.terms'], billSettings.terms);
      billSettings.bankDetails = textOrFallback(map['invoice.bank_details'], '');
      billSettings.signatureCustomer = textOrFallback(
        map['invoice.signature_customer_label'],
        billSettings.signatureCustomer
      );
      billSettings.signatureAuthorized = textOrFallback(
        map['invoice.signature_authorized_label'],
        billSettings.signatureAuthorized
      );
      /* Watermark intentionally disabled for a clean professional invoice. */
      billSettings.showWatermark = false;
      billSettings.currencyCode = textOrFallback(map['app.currency_code'], billSettings.currencyCode);
      billSettings.currencySymbol = textOrFallback(map['app.currency_symbol'], billSettings.currencySymbol);
      billSettings.currencyPosition = textOrFallback(map['app.currency_position'], billSettings.currencyPosition);
    }).catch(function () {
      /* defaults remain */
    });
  }

  function renderContactList() {
    var list = document.getElementById('bill-contact-list');
    if (!list) {
      return;
    }
    var rows = [];
    if (billSettings.phone) {
      rows.push({ label: 'Tel', value: billSettings.phone });
    }
    if (billSettings.whatsapp) {
      rows.push({ label: 'WhatsApp', value: billSettings.whatsapp });
    }
    if (billSettings.email) {
      rows.push({ label: 'Email', value: billSettings.email });
    }
    if (billSettings.website) {
      rows.push({ label: 'Web', value: billSettings.website });
    }
    if (!rows.length) {
      list.hidden = true;
      list.innerHTML = '';
      return;
    }
    list.hidden = false;
    list.innerHTML = rows.map(function (row) {
      return '<span class="bill-contact-item"><span class="label">' +
        global.MBMS_UTILS.escapeHtml(row.label) + ':</span>' +
        global.MBMS_UTILS.escapeHtml(row.value) + '</span>';
    }).join('');
  }

  function renderHeader(sale, status) {
    var logo = document.getElementById('bill-logo');
    var fallback = document.getElementById('bill-logo-fallback');
    var logoUrl = resolveLogoUrl(billSettings.logoUrl);
    if (logo) {
      logo.hidden = false;
      logo.onerror = function () {
        logo.hidden = true;
        if (fallback) {
          fallback.hidden = false;
          var initials = (billSettings.businessName || 'MB')
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map(function (part) { return part.charAt(0).toUpperCase(); })
            .join('');
          fallback.textContent = initials || 'MB';
        }
      };
      logo.onload = function () {
        if (fallback) {
          fallback.hidden = true;
        }
        logo.hidden = false;
      };
      logo.src = logoUrl;
      logo.alt = billSettings.businessName || 'Business logo';
    }

    setText('bill-business-name', billSettings.businessName);
    setText('bill-business-tag', billSettings.tagline || (isPurchaseBill(sale) ? 'Purchase Invoice' : 'Sales Invoice'));

    var addressLines = [billSettings.addressLine1, billSettings.addressLine2]
      .filter(function (line) { return !!line; });
    setText('bill-business-address', addressLines.join('\n'));
    renderContactList();

    var taxEl = document.getElementById('bill-business-tax');
    if (taxEl) {
      if (billSettings.taxId) {
        taxEl.textContent = 'Tax / Reg: ' + billSettings.taxId;
        taxEl.hidden = false;
      } else {
        taxEl.hidden = true;
      }
    }

    setText('bill-number', invoiceNumber(sale));
    setText('bill-date', sale.date || '—');
    setText('bill-province', sale.location || '—');
    setText('bill-currency', billSettings.currencySymbol
      ? (billSettings.currencyCode + ' (' + billSettings.currencySymbol + ')')
      : (billSettings.currencyCode || '—'));

    var statusEl = document.getElementById('bill-status');
    if (statusEl) {
      statusEl.textContent = status.label;
      statusEl.className = 'bill-status ' + (status.className || '');
    }

    var headerNote = document.getElementById('bill-header-note');
    if (headerNote) {
      if (billSettings.headerNote) {
        headerNote.textContent = billSettings.headerNote;
        headerNote.hidden = false;
      } else {
        headerNote.hidden = true;
      }
    }
  }

  function renderParties(sale, status) {
    var partyName = sale.customer || sale.supplier || (isPurchaseBill(sale) ? 'Supplier' : 'Walk-in customer');
    setText('bill-customer-name', partyName);
    setText('bill-customer-phone', sale.customer_phone || sale.supplier_phone || '—');
    setText('bill-customer-address', sale.customer_address || sale.supplier_address || '—');
    setText('bill-seller-name', sale.seller || billSettings.businessName || 'Staff');
    setText('bill-payment-type', paymentLabel(sale, status));

    var partyTitle = document.getElementById('bill-party-title');
    if (partyTitle) {
      partyTitle.textContent = isPurchaseBill(sale) ? 'Supplier' : 'Customer';
    }
    var signCustomer = document.getElementById('bill-sign-customer');
    if (signCustomer && !billSettings.signatureCustomer) {
      signCustomer.textContent = isPurchaseBill(sale) ? 'Supplier signature' : 'Customer signature';
    } else if (signCustomer && isPurchaseBill(sale) && /customer/i.test(billSettings.signatureCustomer || '')) {
      setText('bill-sign-customer', 'Supplier signature');
    }
  }

  function normalizeItems(sale) {
    var items = sale.items || [];
    if (items.length) {
      return items;
    }
    if (sale.product || sale.variant || sale.quantity) {
      return [{
        product: sale.product,
        variant: sale.variant,
        unit: '',
        quantity: sale.quantity,
        quantity_raw: sale.quantity,
        unit_price: sale.price,
        unit_price_raw: sale.price_raw != null ? sale.price_raw : sale.price,
        line_total: sale.total,
        line_total_raw: sale.total_raw != null ? sale.total_raw : sale.total
      }];
    }
    return [];
  }

  function renderItems(sale) {
    var body = document.getElementById('bill-items-body');
    if (!body) {
      return;
    }
    var items = normalizeItems(sale);
    if (!items.length) {
      body.innerHTML = '<tr><td colspan="5" class="text-secondary">No line items on this sale.</td></tr>';
      return;
    }

    body.innerHTML = items.map(function (line, index) {
      var product = line.product || '';
      var variant = line.variant || '';
      var title = product || variant || 'Item';
      var sub = product && variant ? variant : '';
      var qtyRaw = line.quantity_raw != null ? line.quantity_raw : line.quantity;
      // Qty is count only — bag/size stays in the product/variant name.
      var qty = qtyRaw == null || qtyRaw === '' ? '' : String(qtyRaw);
      var unitPrice = line.unit_price_raw != null ? line.unit_price_raw : line.unit_price;
      var lineTotal = line.line_total_raw != null
        ? line.line_total_raw
        : (line.line_total != null
          ? line.line_total
          : (Number(qtyRaw || 0) * Number(unitPrice || 0)));
      return (
        '<tr>' +
        '<td class="bill-col-num">' + (index + 1) + '</td>' +
        '<td class="bill-col-item"><span class="bill-item-title">' +
        global.MBMS_UTILS.escapeHtml(title) + '</span>' +
        (sub ? '<span class="bill-item-sub">' + global.MBMS_UTILS.escapeHtml(sub) + '</span>' : '') +
        '</td>' +
        '<td class="bill-col-qty num">' + global.MBMS_UTILS.escapeHtml(String(qty)) + '</td>' +
        '<td class="bill-col-price num">' + global.MBMS_UTILS.escapeHtml(withCurrency(unitPrice)) + '</td>' +
        '<td class="bill-col-total num">' + global.MBMS_UTILS.escapeHtml(withCurrency(lineTotal)) + '</td>' +
        '</tr>'
      );
    }).join('');
  }

  function renderTotals(sale) {
    var total = sale.total_raw != null ? sale.total_raw : sale.total;
    var paid = sale.paid_raw != null ? sale.paid_raw : sale.paid;
    var remaining = sale.remaining_raw != null ? sale.remaining_raw : sale.remaining;
    var billCurrency = String((sale && sale.currency) || billSettings.currencyCode || 'AFN').toUpperCase() === 'USD'
      ? 'USD'
      : 'AFN';
    var previousAfn = sale.previous_unpaid_afn_raw != null
      ? Number(sale.previous_unpaid_afn_raw)
      : (billCurrency === 'AFN'
        ? Number(sale.previous_unpaid_raw != null ? sale.previous_unpaid_raw : sale.previous_unpaid || 0)
        : 0);
    var previousUsd = sale.previous_unpaid_usd_raw != null
      ? Number(sale.previous_unpaid_usd_raw)
      : (billCurrency === 'USD'
        ? Number(sale.previous_unpaid_raw != null ? sale.previous_unpaid_raw : sale.previous_unpaid || 0)
        : 0);
    var outstandingAfn = sale.total_outstanding_afn_raw != null
      ? Number(sale.total_outstanding_afn_raw)
      : (Number(previousAfn || 0) + (billCurrency === 'AFN' ? Number(remaining || 0) : 0));
    var outstandingUsd = sale.total_outstanding_usd_raw != null
      ? Number(sale.total_outstanding_usd_raw)
      : (Number(previousUsd || 0) + (billCurrency === 'USD' ? Number(remaining || 0) : 0));

    setText('bill-subtotal', withCurrency(total));
    setText('bill-paid', withCurrency(paid));
    setText('bill-remaining', withCurrency(remaining));
    setText('bill-total', withCurrency(total));
    setText('bill-amount-words', amountInWords(total));
    setText('bill-previous-unpaid-afn', withCurrencyCode(Number.isFinite(previousAfn) ? previousAfn : 0, 'AFN'));
    setText('bill-previous-unpaid-usd', withCurrencyCode(Number.isFinite(previousUsd) ? previousUsd : 0, 'USD'));
    setText('bill-total-outstanding-afn', withCurrencyCode(Number.isFinite(outstandingAfn) ? outstandingAfn : 0, 'AFN'));
    setText('bill-total-outstanding-usd', withCurrencyCode(Number.isFinite(outstandingUsd) ? outstandingUsd : 0, 'USD'));
  }

  function renderNotes(sale) {
    var notesWrap = document.getElementById('bill-notes-wrap');
    if (!notesWrap) {
      return;
    }
    if (sale.notes) {
      notesWrap.hidden = false;
      setText('bill-notes', sale.notes);
    } else {
      notesWrap.hidden = true;
    }
  }

  function renderSignatures() {
    setText('bill-sign-customer', billSettings.signatureCustomer);
    setText('bill-sign-authorized', billSettings.signatureAuthorized);
  }

  function renderFooter(sale) {
    var termsWrap = document.getElementById('bill-footer-terms-wrap');
    if (termsWrap) {
      if (billSettings.terms) {
        termsWrap.hidden = false;
        setText('bill-footer-terms', billSettings.terms);
      } else {
        termsWrap.hidden = true;
      }
    }

    var bankWrap = document.getElementById('bill-footer-bank-wrap');
    if (bankWrap) {
      if (billSettings.bankDetails) {
        bankWrap.hidden = false;
        setText('bill-footer-bank', billSettings.bankDetails);
      } else {
        bankWrap.hidden = true;
      }
    }

    setText('bill-footer-note', billSettings.footerNote || 'Thank you for your business.');

    var metaBits = [billSettings.businessName];
    if (sale.location) {
      metaBits.push(sale.location);
    }
    metaBits.push(invoiceNumber(sale));
    metaBits.push('Computer generated invoice');
    setText('bill-footer-meta', metaBits.join(' · '));
  }

  function applySaleCurrency(sale) {
    var code = String((sale && sale.currency) || billSettings.currencyCode || 'AFN').trim().toUpperCase();
    if (code === 'USD') {
      billSettings.currencyCode = 'USD';
      billSettings.currencySymbol = billSettings.currencySymbol === '؋' || !billSettings.currencySymbol
        ? '$'
        : billSettings.currencySymbol;
      if (billSettings.currencySymbol === '$') {
        billSettings.currencyPosition = 'prefix';
      }
      return;
    }
    billSettings.currencyCode = 'AFN';
  }

  function updateEditInvoiceLink(sale) {
    var link = document.getElementById('bill-edit-invoice');
    if (!link) {
      return;
    }
    if (!sale || !sale.id) {
      link.hidden = true;
      return;
    }
    var purchase = isPurchaseBill(sale);
    var page = purchase ? 'purchases.html' : 'sales.html';
    var base = (global.MBMS_NAV && global.MBMS_NAV.asset)
      ? global.MBMS_NAV.asset('pages/' + page)
      : page;
    link.href = base + '?edit=' + encodeURIComponent(sale.id);
    link.hidden = false;
  }

  function renderSale(sale) {
    currentSale = sale;
    var root = document.getElementById('bill-root');
    var error = document.getElementById('bill-error');
    if (error) {
      error.hidden = true;
    }
    if (root) {
      root.hidden = false;
    }

    applyLocationProfile(sale.invoice_profile || {});
    applySaleCurrency(sale);

    var status = paymentStatus(sale);
    var number = invoiceNumber(sale);
    document.title = number + ' · Invoice';
    setText('bill-toolbar-title', number);

    renderHeader(sale, status);
    renderParties(sale, status);
    renderItems(sale);
    renderTotals(sale);
    renderNotes(sale);
    renderSignatures();
    renderFooter(sale);
    updateEditInvoiceLink(sale);
  }

  function customerName(sale) {
    return textOrFallback(
      sale && (sale.customer || sale.supplier),
      isPurchaseBill(sale) ? 'Supplier' : 'Customer'
    );
  }

  function whatsAppText(sale) {
    var number = invoiceNumber(sale);
    var customer = customerName(sale);
    var lines = [];
    lines.push('*' + billSettings.businessName + '*');
    lines.push('Invoice *' + number + '*');
    lines.push((isPurchaseBill(sale) ? 'Supplier' : 'Customer') + ': *' + customer + '*');
    if (sale.location) {
      lines.push('Location: ' + sale.location);
    }
    lines.push('Date: ' + (sale.date || ''));
    lines.push('');
    normalizeItems(sale).forEach(function (line, index) {
      var label = [line.product, line.variant].filter(Boolean).join(' · ') || 'Item';
      var qtyRaw = line.quantity_raw != null ? line.quantity_raw : line.quantity;
      var unitPrice = line.unit_price_raw != null ? line.unit_price_raw : line.unit_price;
      lines.push(
        (index + 1) + '. ' + label + ' — Qty ' + qtyRaw +
        ' × ' + withCurrency(unitPrice)
      );
    });
    lines.push('');
    var total = sale.total_raw != null ? sale.total_raw : sale.total;
    var paid = sale.paid_raw != null ? sale.paid_raw : sale.paid;
    var remaining = sale.remaining_raw != null ? sale.remaining_raw : sale.remaining;
    var previousAfn = sale.previous_unpaid_afn_raw != null
      ? Number(sale.previous_unpaid_afn_raw)
      : 0;
    var previousUsd = sale.previous_unpaid_usd_raw != null
      ? Number(sale.previous_unpaid_usd_raw)
      : 0;
    var outstandingAfn = sale.total_outstanding_afn_raw != null
      ? Number(sale.total_outstanding_afn_raw)
      : previousAfn;
    var outstandingUsd = sale.total_outstanding_usd_raw != null
      ? Number(sale.total_outstanding_usd_raw)
      : previousUsd;
    lines.push('Total: ' + withCurrency(total));
    lines.push('Paid: ' + withCurrency(paid));
    lines.push('Balance: ' + withCurrency(remaining));
    lines.push('Previous unpaid AFN: ' + withCurrencyCode(previousAfn, 'AFN'));
    lines.push('Previous unpaid USD: ' + withCurrencyCode(previousUsd, 'USD'));
    lines.push('Total outstanding AFN: ' + withCurrencyCode(outstandingAfn, 'AFN'));
    lines.push('Total outstanding USD: ' + withCurrencyCode(outstandingUsd, 'USD'));
    if (billSettings.whatsapp || billSettings.phone) {
      lines.push('');
      lines.push('Contact: ' + (billSettings.whatsapp || billSettings.phone));
    }
    lines.push('');
    lines.push('PDF: ' + invoiceFileName(sale));
    return lines.join('\n');
  }

  function loadScript(src) {
    return new Promise(function (resolve, reject) {
      var existing = document.querySelector('script[data-bill-pdf="' + src + '"]');
      if (existing) {
        resolve();
        return;
      }
      var script = document.createElement('script');
      script.src = src;
      script.async = true;
      script.dataset.billPdf = src;
      script.onload = function () { resolve(); };
      script.onerror = function () { reject(new Error('Failed to load ' + src)); };
      document.head.appendChild(script);
    });
  }

  function ensurePdfLibs() {
    if (global.html2canvas && global.jspdf && global.jspdf.jsPDF) {
      return Promise.resolve();
    }
    if (pdfLibsPromise) {
      return pdfLibsPromise;
    }
    pdfLibsPromise = loadScript('https://cdn.jsdelivr.net/npm/html2canvas@1.4.1/dist/html2canvas.min.js')
      .then(function () {
        return loadScript('https://cdn.jsdelivr.net/npm/jspdf@2.5.2/dist/jspdf.umd.min.js');
      })
      .catch(function (error) {
        pdfLibsPromise = null;
        throw error;
      });
    return pdfLibsPromise;
  }

  function safeFilePart(value) {
    return String(value == null ? '' : value)
      .trim()
      .replace(/[^\w.\-]+/g, '_')
      .replace(/_+/g, '_')
      .replace(/^_|_$/g, '');
  }

  function invoiceFileName(sale) {
    var number = safeFilePart(invoiceNumber(sale)) || 'Invoice';
    var customer = safeFilePart(customerName(sale));
    return customer ? (number + '_' + customer + '.pdf') : (number + '.pdf');
  }

  function waitFrames(count) {
    return new Promise(function (resolve) {
      function tick(left) {
        if (left <= 0) {
          resolve();
          return;
        }
        global.requestAnimationFrame(function () {
          tick(left - 1);
        });
      }
      tick(count || 2);
    });
  }

  /**
   * Capture the invoice at a fixed A4 width on every device (phone/desktop),
   * then embed into a real A4 PDF page (210 × 297 mm).
   */
  function buildPdfBlob(sale) {
    var paper = document.getElementById('bill-paper');
    var shell = document.getElementById('bill-root') || document.getElementById('bill-shell');
    if (!paper) {
      return Promise.reject({ message: 'Invoice paper is not ready.' });
    }

    var A4_WIDTH_PX = 794; // 210mm at 96dpi — consistent capture width on all devices
    var previous = {
      paperWidth: paper.style.width,
      paperMaxWidth: paper.style.maxWidth,
      paperMinWidth: paper.style.minWidth,
      paperHeight: paper.style.height,
      paperMinHeight: paper.style.minHeight,
      paperPadding: paper.style.padding,
      paperBoxShadow: paper.style.boxShadow,
      paperBorderRadius: paper.style.borderRadius,
      paperMargin: paper.style.margin,
      shellOverflow: shell ? shell.style.overflow : '',
      shellWidth: shell ? shell.style.width : '',
      captureClass: paper.classList.contains('is-pdf-capture')
    };

    function restoreLayout() {
      paper.style.width = previous.paperWidth;
      paper.style.maxWidth = previous.paperMaxWidth;
      paper.style.minWidth = previous.paperMinWidth;
      paper.style.height = previous.paperHeight;
      paper.style.minHeight = previous.paperMinHeight;
      paper.style.padding = previous.paperPadding;
      paper.style.boxShadow = previous.paperBoxShadow;
      paper.style.borderRadius = previous.paperBorderRadius;
      paper.style.margin = previous.paperMargin;
      paper.classList.remove('is-pdf-capture');
      if (shell) {
        shell.style.overflow = previous.shellOverflow;
        shell.style.width = previous.shellWidth;
      }
    }

    paper.classList.add('is-pdf-capture');
    paper.style.width = A4_WIDTH_PX + 'px';
    paper.style.maxWidth = A4_WIDTH_PX + 'px';
    paper.style.minWidth = A4_WIDTH_PX + 'px';
    paper.style.height = 'auto';
    paper.style.minHeight = '0';
    paper.style.padding = '32px 38px';
    paper.style.boxShadow = 'none';
    paper.style.borderRadius = '0';
    paper.style.margin = '0 auto';
    if (shell) {
      shell.style.overflow = 'visible';
      shell.style.width = Math.max(A4_WIDTH_PX + 40, shell.clientWidth || 0) + 'px';
    }

    return ensurePdfLibs()
      .then(function () {
        return waitFrames(3);
      })
      .then(function () {
        return global.html2canvas(paper, {
          scale: 2,
          width: A4_WIDTH_PX,
          windowWidth: A4_WIDTH_PX,
          useCORS: true,
          allowTaint: true,
          backgroundColor: '#ffffff',
          logging: false,
          scrollX: 0,
          scrollY: 0
        });
      })
      .then(function (canvas) {
        restoreLayout();

        var imgData = canvas.toDataURL('image/jpeg', 0.96);
        var JsPDF = global.jspdf.jsPDF;
        var pdf = new JsPDF({
          orientation: 'portrait',
          unit: 'mm',
          format: 'a4',
          compress: true
        });

        var pageWidth = pdf.internal.pageSize.getWidth();   // 210
        var pageHeight = pdf.internal.pageSize.getHeight(); // 297
        var imgWidth = pageWidth;
        var imgHeight = (canvas.height * imgWidth) / canvas.width;

        // Always produce A4 pages. Short invoices sit on one A4 page;
        // taller invoices continue onto the next A4 page(s).
        if (imgHeight <= pageHeight) {
          pdf.addImage(imgData, 'JPEG', 0, 0, imgWidth, imgHeight, undefined, 'FAST');
        } else {
          var pageCanvas = document.createElement('canvas');
          var pageCtx = pageCanvas.getContext('2d');
          var pxPerMm = canvas.width / imgWidth;
          var pageSlicePx = Math.floor(pageHeight * pxPerMm);
          var sourceOffset = 0;

          while (sourceOffset < canvas.height) {
            var sliceHeight = Math.min(pageSlicePx, canvas.height - sourceOffset);
            pageCanvas.width = canvas.width;
            pageCanvas.height = sliceHeight;
            pageCtx.fillStyle = '#ffffff';
            pageCtx.fillRect(0, 0, pageCanvas.width, pageCanvas.height);
            pageCtx.drawImage(
              canvas,
              0,
              sourceOffset,
              canvas.width,
              sliceHeight,
              0,
              0,
              canvas.width,
              sliceHeight
            );

            var sliceData = pageCanvas.toDataURL('image/jpeg', 0.96);
            var sliceMm = sliceHeight / pxPerMm;
            if (sourceOffset > 0) {
              pdf.addPage('a4', 'portrait');
            }
            pdf.addImage(sliceData, 'JPEG', 0, 0, imgWidth, sliceMm, undefined, 'FAST');
            sourceOffset += sliceHeight;
          }
        }

        // Ensure page format metadata is A4 even for single-page invoices.
        pdf.setProperties({
          title: invoiceNumber(sale) + ' — ' + customerName(sale),
          subject: 'Sale invoice',
          creator: billSettings.businessName || 'MBMS'
        });

        return pdf.output('blob');
      })
      .catch(function (error) {
        restoreLayout();
        throw error;
      });
  }

  function downloadBlob(blob, filename) {
    var url = URL.createObjectURL(blob);
    var link = document.createElement('a');
    link.href = url;
    link.download = filename;
    document.body.appendChild(link);
    link.click();
    link.remove();
    setTimeout(function () {
      URL.revokeObjectURL(url);
    }, 2000);
  }

  function openWhatsAppChat(sale, text) {
    var encoded = encodeURIComponent(text);
    var phone = String(sale.customer_phone || '').replace(/[^\d]/g, '');
    var url = phone
      ? ('https://wa.me/' + phone + '?text=' + encoded)
      : ('https://wa.me/?text=' + encoded);
    global.open(url, '_blank', 'noopener');
  }

  function printPdfBlob(blob) {
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(blob);
      var frame = document.createElement('iframe');
      frame.setAttribute('title', 'Invoice print');
      frame.style.position = 'fixed';
      frame.style.right = '0';
      frame.style.bottom = '0';
      frame.style.width = '0';
      frame.style.height = '0';
      frame.style.border = '0';
      frame.style.opacity = '0';
      frame.style.pointerEvents = 'none';

      function cleanup() {
        setTimeout(function () {
          if (frame.parentNode) {
            frame.parentNode.removeChild(frame);
          }
          URL.revokeObjectURL(url);
        }, 1500);
      }

      frame.onload = function () {
        try {
          var win = frame.contentWindow;
          if (!win) {
            throw new Error('Print frame unavailable.');
          }
          var done = false;
          function finish() {
            if (done) {
              return;
            }
            done = true;
            cleanup();
            resolve();
          }
          win.focus();
          if (typeof win.onafterprint === 'object' || 'onafterprint' in win) {
            win.onafterprint = finish;
          }
          setTimeout(finish, 2000);
          win.print();
        } catch (err) {
          cleanup();
          reject(err);
        }
      };
      frame.onerror = function () {
        cleanup();
        reject(new Error('Could not open invoice for printing.'));
      };

      document.body.appendChild(frame);
      frame.src = url;
    });
  }

  function downloadPdf() {
    if (!currentSale) {
      return Promise.resolve();
    }
    var btn = document.getElementById('bill-download-pdf');
    if (btn && global.MBMS_UI) {
      global.MBMS_UI.setButtonLoading(btn, true);
    }
    return buildPdfBlob(currentSale).then(function (blob) {
      downloadBlob(blob, invoiceFileName(currentSale));
      if (global.MBMS_UI) {
        global.MBMS_UI.notify({ type: 'success', message: 'Invoice PDF downloaded.' });
      }
    }).catch(function (error) {
      if (global.MBMS_UI) {
        global.MBMS_UI.notify({
          type: 'danger',
          title: 'PDF failed',
          message: global.MBMS_UTILS.getErrorMessage(error, 'Could not generate the invoice PDF.')
        });
      }
    }).finally(function () {
      if (btn && global.MBMS_UI) {
        global.MBMS_UI.setButtonLoading(btn, false);
      }
    });
  }

  function printInvoice() {
    if (!currentSale) {
      return Promise.resolve();
    }
    var btn = document.getElementById('bill-print');
    if (btn && global.MBMS_UI) {
      global.MBMS_UI.setButtonLoading(btn, true);
    }
    // Use the same A4 PDF render as Download PDF / WhatsApp so print matches exactly.
    return buildPdfBlob(currentSale).then(function (blob) {
      return printPdfBlob(blob);
    }).catch(function (error) {
      if (global.MBMS_UI) {
        global.MBMS_UI.notify({
          type: 'danger',
          title: 'Print failed',
          message: global.MBMS_UTILS.getErrorMessage(error, 'Could not prepare the invoice for printing.')
        });
      }
    }).finally(function () {
      if (btn && global.MBMS_UI) {
        global.MBMS_UI.setButtonLoading(btn, false);
      }
    });
  }

  function shareWhatsAppPdf() {
    if (!currentSale) {
      return;
    }
    var btn = document.getElementById('bill-whatsapp');
    if (btn && global.MBMS_UI) {
      global.MBMS_UI.setButtonLoading(btn, true);
    }

    var caption = whatsAppText(currentSale);
    var fileName = invoiceFileName(currentSale);

    buildPdfBlob(currentSale).then(function (blob) {
      var file = new File([blob], fileName, { type: 'application/pdf' });
      var canShareFiles = typeof navigator !== 'undefined'
        && typeof navigator.share === 'function'
        && typeof navigator.canShare === 'function'
        && navigator.canShare({ files: [file] });

      var shareTitle = invoiceNumber(currentSale) + ' — ' + customerName(currentSale);

      if (canShareFiles) {
        return navigator.share({
          files: [file],
          title: shareTitle,
          text: caption
        }).then(function () {
          if (global.MBMS_UI) {
            global.MBMS_UI.notify({
              type: 'success',
              message: 'Shared ' + shareTitle + '. Choose WhatsApp if prompted.'
            });
          }
        });
      }

      downloadBlob(blob, fileName);
      openWhatsAppChat(currentSale, caption);
      if (global.MBMS_UI) {
        global.MBMS_UI.notify({
          type: 'success',
          title: 'PDF ready for WhatsApp',
          message: 'Downloaded ' + fileName + '. Attach it in the WhatsApp chat for ' + customerName(currentSale) + '.'
        });
      }
    }).catch(function (error) {
      openWhatsAppChat(currentSale, caption);
      if (global.MBMS_UI) {
        global.MBMS_UI.notify({
          type: 'warning',
          title: 'Opened WhatsApp without PDF',
          message: global.MBMS_UTILS.getErrorMessage(error, 'PDF could not be generated. A text summary was shared instead.')
        });
      }
    }).finally(function () {
      if (btn && global.MBMS_UI) {
        global.MBMS_UI.setButtonLoading(btn, false);
      }
    });
  }

  function loadBill() {
    var id = saleIdFromQuery();
    var kind = billKindFromQuery();
    if (!id) {
      showError(kind === 'purchase'
        ? 'Missing purchase id. Open an invoice from the Purchases page.'
        : 'Missing sale id. Open an invoice from the Sales page.');
      return Promise.resolve();
    }
    if (!global.MBMS_CONFIG || !global.MBMS_CONFIG.getAuthToken || !global.MBMS_CONFIG.getAuthToken()) {
      global.location.href = (global.MBMS_NAV && global.MBMS_NAV.asset)
        ? global.MBMS_NAV.asset('pages/login.html')
        : 'login.html';
      return Promise.resolve();
    }

    var path = kind === 'purchase' ? ('purchases/' + id) : ('sales/' + id);
    return loadSettings().then(function () {
      return global.MBMS_API.get(path);
    }).then(function (response) {
      var sale = global.MBMS_UTILS.unwrap(response.data) || response.data || {};
      if (!sale.id) {
        throw { message: kind === 'purchase' ? 'Purchase invoice was not found.' : 'Sale invoice was not found.' };
      }
      if (!sale.kind) {
        sale.kind = kind;
      }
      renderSale(sale);
    }).catch(function (error) {
      showError(global.MBMS_UTILS.getErrorMessage(
        error,
        kind === 'purchase' ? 'Unable to load this purchase invoice.' : 'Unable to load this sale invoice.'
      ));
    });
  }

  global.MBMS_PAGE = {
    title: 'Sale Invoice',
    prefetchLocations: false,
    onReady: function () {
      var printBtn = document.getElementById('bill-print');
      var pdfBtn = document.getElementById('bill-download-pdf');
      var waBtn = document.getElementById('bill-whatsapp');
      if (printBtn) {
        printBtn.addEventListener('click', printInvoice);
      }
      if (pdfBtn) {
        pdfBtn.addEventListener('click', downloadPdf);
      }
      if (waBtn) {
        waBtn.addEventListener('click', shareWhatsAppPdf);
      }
      loadBill();
    }
  };
})(window);
