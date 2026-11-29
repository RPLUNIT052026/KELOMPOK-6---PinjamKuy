/* PinjamKuy - Sprint 3: panel admin (hanya baca).
 * Dimuat setelah app.js dan mendaftarkan halaman #/admin lewat window.PinjamKuy.
 */
(() => {
  'use strict';

  const { api, h, table, badge, rupiah, tgl, registerView } = window.PinjamKuy;

  const stat = (label, value) =>
    h('div', { class: 'stat' }, h('span', { class: 'muted' }, label), h('strong', {}, String(value)));

  registerView('/admin', async () => {
    const [stats, users, items, loans] = await Promise.all([
      api('admin/stats'), api('admin/users'), api('admin/items'), api('admin/loans'),
    ]);

    return h('section', {},
      h('h1', {}, 'Panel Admin'),
      h('div', { class: 'stats' },
        stat('Pengguna', stats.users),
        stat('Barang', stats.items),
        stat('Peminjaman', stats.loans),
        stat('Menunggu keputusan', stats.loans_status.menunggu)),
      h('div', { class: 'status-row' },
        Object.entries(stats.loans_status).map(([status, n]) => h('span', {}, badge(status), ` ${n}`))),

      h('h2', {}, 'Semua Peminjaman'),
      loans.length
        ? table(['#', 'Barang', 'Pemilik', 'Peminjam', 'Tanggal', 'Total', 'Status'], loans.map((l) => [
          String(l.id), l.nama_barang, l.owner_nama, l.borrower_nama,
          `${tgl(l.tanggal_mulai)} – ${tgl(l.tanggal_selesai)}`, rupiah(l.total_biaya), badge(l.status),
        ]))
        : h('div', { class: 'empty' }, 'Belum ada peminjaman.'),

      h('h2', {}, 'Pengguna'),
      table(['#', 'Nama', 'Email', 'No. HP', 'Peran'], users.map((u) => [
        String(u.id), u.nama, u.email, u.no_hp || '-', u.role,
      ])),

      h('h2', {}, 'Barang'),
      table(['#', 'Barang', 'Pemilik', 'Kategori', 'Harga / hari', 'Status'], items.map((it) => [
        String(it.id), it.nama_barang, it.owner_nama, it.nama_kategori || '-', rupiah(it.harga_per_hari), badge(it.status),
      ])));
  }, { auth: 'admin' });
})();
