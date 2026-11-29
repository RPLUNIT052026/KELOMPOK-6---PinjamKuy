/* PinjamKuy - Sprint 3 (frontend). JavaScript murni, tanpa library.
 *
 * Semua teks dari server disisipkan lewat textContent / append(string),
 * bukan innerHTML, sehingga nama barang atau nama pengguna yang berisi
 * tag HTML tidak akan dijalankan (aman dari XSS).
 */
(() => {
  'use strict';

  // Alamat API. Susunan folder: sprint-3/Backend dan sprint-3/frontend/public.
  // Jika letak foldernya berbeda, set window.PINJAMKUY_API sebelum app.js dimuat.
  const API_URL = window.PINJAMKUY_API || '../../Backend/index.php';

  const state = { user: null, categories: [] };
  const views = [];
  let routeToken = 0;

  /* ---------------- Utilitas ---------------- */

  class ApiError extends Error {
    constructor(status, message, errors) {
      super(message);
      this.status = status;
      this.errors = errors || {};
    }
  }

  async function api(route, { method = 'GET', body, query } = {}) {
    const url = new URL(API_URL, location.href);
    url.searchParams.set('r', route);
    for (const [k, v] of Object.entries(query || {})) {
      if (v !== '' && v != null) url.searchParams.set(k, v);
    }
    const opt = { method, credentials: 'same-origin', headers: {} };
    if (method !== 'GET') {
      opt.headers['Content-Type'] = 'application/json';
      opt.body = JSON.stringify(body || {});
    }

    let res;
    try {
      res = await fetch(url, opt);
    } catch {
      throw new ApiError(0, 'Tidak bisa terhubung ke server. Pastikan Apache dan MySQL di XAMPP sudah menyala.');
    }
    let json = null;
    try { json = await res.json(); } catch { /* respons bukan JSON */ }

    if (!res.ok) {
      throw new ApiError(res.status, (json && json.error) || `Terjadi kesalahan (${res.status})`, json && json.errors);
    }
    return json ? json.data : null;
  }

  /** Buat elemen DOM. Anak berupa string selalu dimasukkan sebagai teks. */
  function h(tag, attrs, ...kids) {
    const el = document.createElement(tag);
    let value;
    for (const [k, v] of Object.entries(attrs || {})) {
      if (v == null || v === false) continue;
      if (k === 'class') el.className = v;
      else if (k === 'value') value = v; // diisi setelah <option> ada
      else if (k.startsWith('on') && typeof v === 'function') el.addEventListener(k.slice(2), v);
      else el.setAttribute(k, v === true ? '' : String(v));
    }
    for (const kid of kids.flat(Infinity)) {
      if (kid == null || kid === false) continue;
      el.append(kid);
    }
    if (value !== undefined) el.value = value;
    return el;
  }

  const rupiah = (n) =>
    new Intl.NumberFormat('id-ID', { style: 'currency', currency: 'IDR', maximumFractionDigits: 0 }).format(n);

  const parseYmd = (s) => s.split('-').map(Number);

  const tgl = (s) => {
    const [y, m, d] = parseYmd(s);
    return new Date(y, m - 1, d).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
  };

  const todayStr = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  };

  /** Jumlah hari, hari mulai dan selesai sama-sama dihitung (sama dengan backend). */
  const daysBetween = (a, b) => {
    const [y1, m1, d1] = parseYmd(a);
    const [y2, m2, d2] = parseYmd(b);
    return Math.round((Date.UTC(y2, m2 - 1, d2) - Date.UTC(y1, m1 - 1, d1)) / 86400000) + 1;
  };

  const STATUS_LABEL = {
    menunggu: 'Menunggu', disetujui: 'Disetujui', ditolak: 'Ditolak',
    dipinjam: 'Dipinjam', selesai: 'Selesai', tersedia: 'Tersedia',
  };
  const badge = (s) => h('span', { class: `badge ${s}` }, STATUS_LABEL[s] || s);

  let toastTimer;
  function toast(msg, isError = false) {
    const el = document.getElementById('toast');
    el.textContent = msg;
    el.className = 'show' + (isError ? ' error' : '');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => { el.className = ''; }, 4000);
  }

  let fieldCounter = 0;
  function field(label, input) {
    if (!input.id) input.id = `f${++fieldCounter}`;
    return h('div', { class: 'field' }, h('label', { for: input.id }, label), input);
  }

  function formError(el, err) {
    const lines = [err.message, ...Object.values(err.errors || {})];
    el.replaceChildren(...[...new Set(lines)].map((t) => h('div', {}, t)));
  }

  function table(headers, rows) {
    return h('div', { class: 'table-wrap' },
      h('table', { class: 'table' },
        h('thead', {}, h('tr', {}, headers.map((t) => h('th', { scope: 'col' }, t)))),
        h('tbody', {}, rows.map((r) => h('tr', {}, r.map((c) => h('td', {}, c)))))));
  }

  /** Pasang handler submit yang menonaktifkan tombol selama permintaan berjalan. */
  function onSubmit(msgEl, fn) {
    return async (e) => {
      e.preventDefault();
      msgEl.replaceChildren();
      const btn = e.submitter;
      if (btn) btn.disabled = true;
      try {
        await fn();
      } catch (err) {
        formError(msgEl, err);
      } finally {
        if (btn) btn.disabled = false;
      }
    };
  }

  /* ---------------- Router ---------------- */

  const $app = () => document.getElementById('app');
  const mount = (node) => $app().replaceChildren(node);

  function go(path) {
    if (location.hash === '#' + path) route();
    else location.hash = path;
  }

  function registerView(path, fn, opts = {}) {
    views.push({ re: new RegExp('^' + path.replace(':id', '(\\d+)') + '$'), fn, auth: opts.auth || null });
  }

  function handleError(e) {
    if (e instanceof ApiError && e.status === 401) {
      state.user = null;
      toast('Silakan masuk terlebih dahulu.', true);
      go('/login');
      return;
    }
    mount(h('div', { class: 'empty error' }, e.message || 'Terjadi kesalahan.'));
  }

  async function route() {
    const token = ++routeToken;
    const path = location.hash.replace(/^#/, '') || '/';
    renderNav();

    const view = views.find((v) => v.re.test(path));
    if (!view) { mount(h('div', { class: 'empty' }, 'Halaman tidak ditemukan.')); return; }
    if (view.auth && !state.user) { go('/login'); return; }
    if (view.auth === 'admin' && state.user.role !== 'admin') {
      mount(h('div', { class: 'empty' }, 'Halaman ini khusus admin.'));
      return;
    }

    mount(h('p', { class: 'muted' }, 'Memuat…'));
    try {
      const node = await view.fn(...path.match(view.re).slice(1));
      if (token === routeToken) mount(node);
    } catch (e) {
      if (token === routeToken) handleError(e);
    }
  }

  function renderNav() {
    const cur = location.hash || '#/';
    const link = (href, label) => h('a', { href, 'aria-current': cur === href ? 'page' : null }, label);
    const items = [link('#/', 'Katalog')];

    if (state.user) {
      items.push(link('#/barang-saya', 'Barang Saya'), link('#/permintaan', 'Permintaan Masuk'), link('#/riwayat', 'Riwayat Saya'));
      if (state.user.role === 'admin') items.push(link('#/admin', 'Admin'));
      items.push(
        h('span', { class: 'who' }, state.user.nama),
        h('button', { class: 'btn btn-light', type: 'button', onclick: logout }, 'Keluar'));
    } else {
      items.push(link('#/login', 'Masuk'), link('#/register', 'Daftar'));
    }
    document.getElementById('nav').replaceChildren(...items);
  }

  async function logout() {
    try { await api('logout', { method: 'POST' }); } catch { /* tetap keluar di sisi klien */ }
    state.user = null;
    toast('Kamu sudah keluar.');
    go('/');
  }

  /* ---------------- Halaman: katalog & detail ---------------- */

  const isHttpUrl = (s) => typeof s === 'string' && /^https?:\/\//i.test(s);

  function itemImage(it) {
    return isHttpUrl(it.foto)
      ? h('img', { src: it.foto, alt: it.nama_barang, loading: 'lazy', referrerpolicy: 'no-referrer' })
      : h('span', { class: 'placeholder', 'aria-hidden': 'true' }, it.nama_barang.charAt(0).toUpperCase());
  }

  function itemCard(it) {
    return h('a', { class: 'card', href: `#/item/${it.id}` },
      h('div', { class: 'card-img' }, itemImage(it)),
      h('div', { class: 'card-body' },
        h('div', { class: 'row' }, h('span', { class: 'category' }, it.nama_kategori || 'Lainnya'), badge(it.status)),
        h('h3', {}, it.nama_barang),
        h('p', { class: 'muted' }, `Pemilik: ${it.owner_nama}`),
        h('p', { class: 'price' }, `${rupiah(it.harga_per_hari)} / hari`)));
  }

  registerView('/', async () => {
    const grid = h('div', { class: 'grid' });
    const q = h('input', { type: 'search', placeholder: 'Cari barang…', 'aria-label': 'Cari barang' });
    const cat = h('select', { 'aria-label': 'Kategori' },
      h('option', { value: '' }, 'Semua kategori'),
      state.categories.map((c) => h('option', { value: c.id }, c.nama_kategori)));

    async function load() {
      const rows = await api('items', { query: { q: q.value.trim(), category: cat.value } });
      grid.replaceChildren(...(rows.length ? rows.map(itemCard) : [h('div', { class: 'empty' }, 'Barang tidak ditemukan.')]));
    }
    const safeLoad = () => load().catch(handleError);

    let timer;
    q.addEventListener('input', () => { clearTimeout(timer); timer = setTimeout(safeLoad, 300); });
    cat.addEventListener('change', safeLoad);

    await load();
    return h('section', {}, h('h1', {}, 'Katalog Barang'), h('div', { class: 'filters' }, q, cat), grid);
  });

  /** UC-07 Ajukan Peminjaman */
  function loanForm(it) {
    const mulai = h('input', { type: 'date', min: todayStr(), required: true });
    const selesai = h('input', { type: 'date', min: todayStr(), required: true });
    const total = h('p', { class: 'total' }, 'Pilih tanggal untuk melihat total biaya.');
    const msg = h('div', { class: 'form-msg', role: 'alert' });

    function recalc() {
      if (mulai.value && selesai.value && selesai.value >= mulai.value) {
        const d = daysBetween(mulai.value, selesai.value);
        total.textContent = `${d} hari × ${rupiah(it.harga_per_hari)} = ${rupiah(d * it.harga_per_hari)}`;
      } else {
        total.textContent = 'Pilih tanggal untuk melihat total biaya.';
      }
    }
    mulai.addEventListener('change', () => {
      selesai.min = mulai.value || todayStr();
      recalc();
    });
    selesai.addEventListener('change', recalc);

    return h('form', {
      class: 'loan-box',
      onsubmit: onSubmit(msg, async () => {
        await api('loans', {
          method: 'POST',
          body: { item_id: it.id, tanggal_mulai: mulai.value, tanggal_selesai: selesai.value },
        });
        toast('Pengajuan terkirim. Menunggu persetujuan pemilik.');
        go('/riwayat');
      }),
    },
      h('h2', {}, 'Ajukan Peminjaman'),
      h('div', { class: 'two' }, field('Tanggal mulai', mulai), field('Tanggal selesai', selesai)),
      total, msg,
      h('button', { class: 'btn btn-primary', type: 'submit' }, 'Ajukan Peminjaman'));
  }

  registerView('/item/:id', async (id) => {
    const it = await api(`items/${id}`);

    let loanBlock;
    if (!state.user) {
      loanBlock = h('p', { class: 'loan-box muted' }, 'Masuk dulu untuk mengajukan peminjaman. ', h('a', { href: '#/login' }, 'Masuk'));
    } else if (state.user.id === it.owner_id) {
      loanBlock = h('p', { class: 'loan-box muted' }, 'Ini barang milikmu.');
    } else {
      loanBlock = loanForm(it);
    }

    const booked = it.booked.length
      ? h('div', { class: 'notice' },
        h('strong', {}, 'Sudah dipesan pada tanggal:'),
        h('ul', {}, it.booked.map((b) => h('li', {}, `${tgl(b.tanggal_mulai)} – ${tgl(b.tanggal_selesai)}`))))
      : null;

    return h('section', {},
      h('p', { class: 'back' }, h('a', { href: '#/' }, '← Kembali ke katalog')),
      h('div', { class: 'detail' },
        h('div', { class: 'detail-image' }, itemImage(it)),
        h('div', { class: 'panel' },
          h('div', { class: 'row' }, h('span', { class: 'category' }, it.nama_kategori || 'Lainnya'), badge(it.status)),
          h('h1', {}, it.nama_barang),
          h('p', { class: 'price big' }, `${rupiah(it.harga_per_hari)} / hari`),
          h('p', { class: 'desc' }, it.deskripsi || 'Tidak ada deskripsi.'),
          h('dl', { class: 'facts' },
            h('dt', {}, 'Kondisi'), h('dd', {}, it.kondisi),
            h('dt', {}, 'Pemilik'), h('dd', {}, it.owner_nama)),
          booked,
          loanBlock)));
  });

  /* ---------------- Halaman: akun ---------------- */

  registerView('/login', async () => {
    if (state.user) return h('div', { class: 'empty' }, 'Kamu sudah masuk. ', h('a', { href: '#/' }, 'Ke katalog'));

    const msg = h('div', { class: 'form-msg', role: 'alert' });
    const email = h('input', { type: 'email', required: true, autocomplete: 'email' });
    const pass = h('input', { type: 'password', required: true, autocomplete: 'current-password' });

    return h('form', {
      class: 'panel narrow',
      onsubmit: onSubmit(msg, async () => {
        state.user = await api('login', { method: 'POST', body: { email: email.value, password: pass.value } });
        toast(`Halo, ${state.user.nama}!`);
        go('/');
      }),
    },
      h('h1', {}, 'Masuk'),
      field('Email', email), field('Password', pass), msg,
      h('button', { class: 'btn btn-primary', type: 'submit' }, 'Masuk'),
      h('p', { class: 'muted' }, 'Belum punya akun? ', h('a', { href: '#/register' }, 'Daftar')));
  });

  registerView('/register', async () => {
    if (state.user) return h('div', { class: 'empty' }, 'Kamu sudah masuk. ', h('a', { href: '#/' }, 'Ke katalog'));

    const msg = h('div', { class: 'form-msg', role: 'alert' });
    const nama = h('input', { type: 'text', required: true, maxlength: 100, autocomplete: 'name' });
    const email = h('input', { type: 'email', required: true, autocomplete: 'email' });
    const hp = h('input', { type: 'tel', placeholder: '08123456789 (opsional)', autocomplete: 'tel' });
    const pass = h('input', { type: 'password', required: true, minlength: 8, maxlength: 72, autocomplete: 'new-password' });

    return h('form', {
      class: 'panel narrow',
      onsubmit: onSubmit(msg, async () => {
        await api('register', {
          method: 'POST',
          body: { nama: nama.value, email: email.value, no_hp: hp.value, password: pass.value },
        });
        toast('Registrasi berhasil. Silakan masuk.');
        go('/login');
      }),
    },
      h('h1', {}, 'Daftar'),
      field('Nama lengkap', nama), field('Email', email), field('Nomor HP', hp), field('Password (minimal 8 karakter)', pass), msg,
      h('button', { class: 'btn btn-primary', type: 'submit' }, 'Daftar'),
      h('p', { class: 'muted' }, 'Sudah punya akun? ', h('a', { href: '#/login' }, 'Masuk')));
  });

  /* ---------------- Halaman: peminjam ---------------- */

  const periode = (l) => `${tgl(l.tanggal_mulai)} – ${tgl(l.tanggal_selesai)}`;

  registerView('/riwayat', async () => {
    const rows = await api('loans/mine');
    return h('section', {},
      h('h1', {}, 'Riwayat Peminjaman Saya'),
      rows.length
        ? table(['Barang', 'Pemilik', 'Tanggal', 'Total', 'Status', 'Kontak pemilik'], rows.map((l) => [
          h('a', { href: `#/item/${l.item_id}` }, l.nama_barang),
          l.owner_nama, periode(l), rupiah(l.total_biaya), badge(l.status), l.kontak_pemilik || '-',
        ]))
        : h('div', { class: 'empty' }, 'Belum ada peminjaman. ', h('a', { href: '#/' }, 'Cari barang untuk dipinjam')),
      h('p', { class: 'muted' }, 'Kontak pemilik baru muncul setelah pengajuanmu disetujui.'));
  }, { auth: 'user' });

  /* ---------------- Halaman: pemilik ---------------- */

  /** UC-11 Setujui atau Tolak Pengajuan, plus serah-terima dan pengembalian. */
  const ACTIONS = {
    menunggu: [['setujui', 'Setujui', 'btn-success'], ['tolak', 'Tolak', 'btn-danger']],
    disetujui: [['serahkan', 'Barang diserahkan', 'btn-primary']],
    dipinjam: [['kembalikan', 'Barang dikembalikan', 'btn-dark']],
  };

  async function act(loan, action, label, btn) {
    if (action === 'tolak' && !confirm(`Tolak pengajuan ${loan.borrower_nama} untuk "${loan.nama_barang}"?`)) return;
    btn.disabled = true;
    try {
      await api(`loans/${loan.id}`, { method: 'PATCH', body: { action } });
      toast(`Berhasil: ${label}`);
    } catch (e) {
      if (e.status === 401) { handleError(e); return; }
      toast(e.message, true);
    }
    route(); // muat ulang daftar, juga setelah gagal karena status bisa saja sudah berubah
  }

  registerView('/permintaan', async () => {
    const rows = await api('loans/incoming');
    return h('section', {},
      h('h1', {}, 'Permintaan Peminjaman Masuk'),
      rows.length
        ? table(['Barang', 'Peminjam', 'Tanggal', 'Total', 'Status', 'Kontak peminjam', 'Aksi'], rows.map((l) => [
          l.nama_barang, l.borrower_nama, periode(l), rupiah(l.total_biaya), badge(l.status), l.kontak_peminjam || '-',
          h('div', { class: 'actions' }, (ACTIONS[l.status] || []).map(([action, label, cls]) =>
            h('button', { class: `btn ${cls}`, type: 'button', onclick: (ev) => act(l, action, label, ev.currentTarget) }, label))),
        ]))
        : h('div', { class: 'empty' }, 'Belum ada permintaan untuk barang milikmu.'));
  }, { auth: 'user' });

  registerView('/barang-saya', async () => {
    const rows = await api('items', { query: { mine: '1' } });

    const msg = h('div', { class: 'form-msg', role: 'alert' });
    const nama = h('input', { type: 'text', required: true, maxlength: 150 });
    const kat = h('select', { required: true },
      h('option', { value: '' }, 'Pilih kategori'),
      state.categories.map((c) => h('option', { value: c.id }, c.nama_kategori)));
    const kond = h('select', {}, ['baik', 'baru', 'cukup'].map((k) => h('option', { value: k }, k)));
    const harga = h('input', { type: 'number', min: 1, step: 1, required: true, inputmode: 'numeric' });
    const foto = h('input', { type: 'url', placeholder: 'https://… (opsional)' });
    const desk = h('textarea', { rows: 3, maxlength: 2000 });

    const form = h('form', {
      class: 'panel',
      onsubmit: onSubmit(msg, async () => {
        await api('items', {
          method: 'POST',
          body: {
            nama_barang: nama.value, category_id: Number(kat.value), kondisi: kond.value,
            harga_per_hari: Number(harga.value), foto: foto.value, deskripsi: desk.value,
          },
        });
        toast('Barang ditambahkan ke katalog.');
        route();
      }),
    },
      h('h2', { style: 'margin-top:0' }, 'Tambah Barang'),
      field('Nama barang', nama), field('Kategori', kat),
      h('div', { class: 'two' }, field('Kondisi', kond), field('Harga / hari (Rp)', harga)),
      field('URL foto', foto), field('Deskripsi', desk), msg,
      h('button', { class: 'btn btn-primary', type: 'submit' }, 'Simpan Barang'));

    return h('section', {},
      h('h1', {}, 'Barang Saya'),
      h('div', { class: 'two-col' },
        form,
        rows.length
          ? table(['Barang', 'Kategori', 'Harga / hari', 'Status'], rows.map((it) => [
            h('a', { href: `#/item/${it.id}` }, it.nama_barang), it.nama_kategori || '-', rupiah(it.harga_per_hari), badge(it.status),
          ]))
          : h('div', { class: 'empty' }, 'Kamu belum memasang barang.')));
  }, { auth: 'user' });

  /* ---------------- Mulai ---------------- */

  // Dipakai admin.js
  window.PinjamKuy = { api, h, table, badge, rupiah, tgl, toast, registerView, state, go };

  async function init() {
    window.addEventListener('hashchange', route);
    try {
      [state.user, state.categories] = await Promise.all([api('me'), api('categories')]);
    } catch (e) {
      renderNav();
      mount(h('div', { class: 'empty error' }, e.message));
      return;
    }
    route();
  }

  document.addEventListener('DOMContentLoaded', init);
})();
