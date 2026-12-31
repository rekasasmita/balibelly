<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

$auth = sb_auth_user();
$user = $auth['user'] ?? null;
$meta = is_array($user) ? ($user['user_metadata'] ?? []) : [];

$me = $user ? [
    'id' => $user['id'] ?? '',
    'email' => $user['email'] ?? '',
    'nama' => $meta['name'] ?? ($user['email'] ?? 'User'),
    'name' => $meta['name'] ?? ($user['email'] ?? 'User'),
    'role' => $meta['role'] ?? 'Owner',
] : null;

$db = $auth ? sb_load_db($auth) : ['items' => [], 'tx' => []];
$ui = $_SESSION['ui'] ?? [
    'page' => ($me && ($me['role'] ?? 'Owner') === 'Owner') ? 'Dashboard' : 'Data Barang',
    'cart' => [],
    'tipe' => 'Keluar',
];

// Bersihkan cart session agar tidak membawa entry rusak/null saat reload
$cleanCart = [];
if (is_array($ui['cart'] ?? null)) {
    foreach ($ui['cart'] as $sku => $qty) {
        $q = (int) $qty;
        if (is_string($sku) && $sku !== '' && $q > 0) {
            $cleanCart[$sku] = $q;
        }
    }
}
$_SESSION['ui']['cart'] = $cleanCart;
?>
<!doctype html>
<html lang="id">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover" />
    <title>BaliBelly</title>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;600;800&display=swap" rel="stylesheet" />
    <link rel="stylesheet" href="css/style.css" />
  </head>
  <body>
    <div id="root"></div>
    <dialog id="dlg"></dialog>
    <div id="toast" role="status"></div>

    <script>
      const MIN = <?= (int) MIN_STOCK ?>;
      let db = <?= json_encode($db, JSON_UNESCAPED_UNICODE) ?>;
      let me = <?= json_encode($me, JSON_UNESCAPED_UNICODE) ?>;
      let page = <?= json_encode($ui['page'] ?? 'Data Barang', JSON_UNESCAPED_UNICODE) ?>;
      // Mulai kosong tiap buka/reload (kalau mau persist, ganti ke <?= json_encode($cleanCart, JSON_UNESCAPED_UNICODE) ?>)
      let cart = {};
      let tipe = "Keluar";
      let q = "";
      let kat = "";
      let f = { dari: "", ke: "", jenis: "" };
      let users = [];
      let usersLoaded = false;
      globalThis.__me = me;
      globalThis.db = db;
      globalThis.MIN = MIN;

      const $ = (s) => document.querySelector(s);
      const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => "&#" + c.charCodeAt(0) + ";");
      const rp = (n) => "Rp" + Number(n || 0).toLocaleString("id-ID");
      const iso = (d) => d.getFullYear() + "-" + String(d.getMonth() + 1).padStart(2, "0") + "-" + String(d.getDate()).padStart(2, "0");
      const ago = (n) => { const d = new Date(); d.setDate(d.getDate() - n); return iso(d); };
      let tt;
      const toast = (m) => { $("#toast").textContent = m; clearTimeout(tt); tt = setTimeout(() => ($("#toast").textContent = ""), 3500); };
      const owner = () => globalThis.__me?.role === "Owner";

      async function api(action, body = null) {
        const res = await fetch("api.php?action=" + encodeURIComponent(action), {
          method: "POST",
          headers: { "Content-Type": "application/json" },
          body: body ? JSON.stringify(body) : "{}",
        });
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.error) throw new Error(data.error || "Permintaan gagal.");
        return data;
      }

      const status = (b) => b.stok <= 0 ? "Habis" :b.stok <= MIN ? "Menipis" : "Aman";
      const badge = (b) => `<span class="badge ${status(b)}">${status(b)}</span>`;
      const table = (h, rows) => `<div class="scroll"><table><tr>${h.map((x) => `<th>${x}</th>`).join("")}</tr>${rows || `<tr><td colspan="${h.length}">Tidak ada data yang cocok.</td></tr>`}</table></div>`;
      const opt = (list, v, all) => `<option value="">${all}</option>` + list.map((x) => `<option ${x === v ? "selected" : ""}>${esc(x)}</option>`).join("");
      const cats = () => [...new Set((db.items || []).map((b) => b.kat).filter(Boolean))];
      const found = () => (db.items || []).filter((b) => (b.nama + " " + b.sku).toLowerCase().includes((q || "").toLowerCase()) && (!kat || b.kat === kat));
      const item = (s) => (db.items || []).find((b) => b.sku === s);
      const report = () => (db.tx || [])
      .filter((t) => (!f.dari || t.tgl >= f.dari) && (!f.ke || t.tgl <= f.ke) && (!f.jenis || t.jenis === f.jenis))
      .sort((a, b) => {
        const ka = `${a.tgl || ""} ${a.jam || ""}`;
        const kb = `${b.tgl || ""} ${b.jam || ""}`;
        if (ka !== kb) return kb.localeCompare(ka);
        return String(b.id || "").localeCompare(String(a.id || ""));
      });

      function renderUserTable() {
        const rows = (users || []).map((u) => {
          const isSelf = u.id === me?.id;
          return `<tr>
            <td>${esc(u.name || "-")}</td>
            <td>${esc(u.email || "-")}</td>
            <td><span class="badge">${esc(u.role || "Pegawai")}</span></td>
            <td>
              <button data-act="uedit" data-v="${esc(u.id)}">Edit</button>
              <button data-act="udel" data-v="${esc(u.id)}" ${isSelf ? "disabled title='Tidak bisa menghapus akun sendiri'" : ""}>Hapus</button>
            </td>
          </tr>`;
        }).join("");
        return table(["Nama", "Email", "Role", "Aksi"], rows);
      }

      async function loadUsers(force = false) {
        if (!owner()) return;
        if (usersLoaded && !force) return;
        const el = $("#userList");
        if (el && !users.length) el.innerHTML = `<p>Memuat daftar pegawai...</p>`;
        try {
          const res = await api("list_users");
          users = Array.isArray(res.users) ? res.users : [];
          usersLoaded = true;
          if ($("#userList")) $("#userList").innerHTML = renderUserTable();
        } catch (err) {
          if ($("#userList")) $("#userList").innerHTML = `<div class="card"><p>${esc(err.message || "Gagal memuat daftar pegawai.")}</p></div>`;
        }
      }

      const views = {
        Dashboard() {
          const items = db.items || [], tx = db.tx || [];
          const low = items.filter((b) => status(b) !== "Aman");
          const days = [6,5,4,3,2,1,0].map((n) => {
            const day = ago(n);
            const sum = (j) => tx.filter((t) => t.tgl === day && t.jenis === j).reduce((a, t) => a + (Number(t.qty) || 0), 0);
            return { d: day, m: sum("Masuk"), k: sum("Keluar") };
          });
          const max = Math.max(1, ...days.flatMap((x) => [x.m, x.k]));
          const today = new Set(tx.filter((t) => t.tgl === ago(0)).map((t) => t.id)).size;
          return `<div class="stats">${[["Total jenis barang", items.length],["Total stok", items.reduce((a, b) => a + (Number(b.stok) || 0), 0)],["Transaksi hari ini", today],["Stok menipis atau habis", low.length, "warn"]].map(([a,b,c]) => `<div class="card ${c || ""}">${a}<strong>${b}</strong></div>`).join("")}</div>
          <div class="card"><h2>Barang masuk dan keluar, 7 hari terakhir</h2><p><span class="key" style="background:var(--c)"></span> Masuk &nbsp; <span class="key"></span> Keluar</p>
          <div class="chart">${days.map((x) => `<div class="day"><div class="bars"><i style="height:${(x.m/max)*100}%" title="Masuk ${x.m}"></i><i style="height:${(x.k/max)*100}%" title="Keluar ${x.k}"></i></div>${x.d.slice(8)}/${x.d.slice(5,7)}</div>`).join("")}</div></div><br>
          <div class="card"><h2>Perlu segera direstock</h2>${table(["Barang","Sisa","Status"], low.map((b) => `<tr><td>${esc(b.nama)}</td><td>${b.stok} ${esc(b.sat)}</td><td>${badge(b)}</td></tr>`).join(""))}</div>`;
        },
        "Data Barang": () => `<div class="row"><input id="q" placeholder="Cari nama atau SKU" value="${esc(q)}"><select id="kat">${opt(cats(), kat, "Semua kategori")}</select><button class="p" data-act="form">Tambah barang</button></div><br><div id="list">${lists["Data Barang"]()}</div>`,
        Kasir: () => `<div class="pos"><section><div class="row"><input id="q" placeholder="Cari produk atau SKU" value="${esc(q)}"><select id="kat">${opt(cats(), kat, "Semua kategori")}</select></div><div id="list">${lists.Kasir()}</div></section><section class="card" id="cart">${cartView()}</section></div>`,
        Laporan: () => `<div class="row noprint"><label>Dari <input type="date" id="dari" value="${f.dari || ""}"></label><label>Sampai <input type="date" id="ke" value="${f.ke || ""}"></label><select id="jenis">${opt(["Masuk","Keluar"], f.jenis || "", "Semua jenis")}</select><button class="p" data-act="csv">Export CSV</button><button data-act="print">Cetak</button></div><br><h2>Riwayat transaksi dan mutasi stok</h2><div id="list">${lists.Laporan()}</div>`,
        Pegawai() {
          if (!owner()) return `<div class="card"><p>Akses kelola pegawai khusus Owner.</p></div>`;
          setTimeout(() => loadUsers(false), 0);
          return `<div class="row"><button class="p" data-act="uadd">Tambah pegawai</button><button data-act="urefresh">Refresh</button></div><br><div id="userList">${renderUserTable()}</div>`;
        },
      };

      const lists = {
        "Data Barang": () => {
          const isOwn = owner();
          return table(["SKU","Nama","Kategori","Harga","Stok","Status", ...(isOwn ? ["Aksi"] : [])],
            found().map((b) => `<tr><td>${esc(b.sku)}</td><td>${esc(b.nama)}</td><td>${esc(b.kat)}</td><td>${rp(b.harga)}</td><td>${b.stok} ${esc(b.sat)}</td><td>${badge(b)}</td>${isOwn ? `<td><button data-act="stock_in" data-v="${esc(b.sku)}">Stok +</button> <button data-act="form" data-v="${esc(b.sku)}">Edit</button> <button data-act="del" data-v="${esc(b.sku)}">Hapus</button></td>` : ""}</tr>`).join(""));
        },
        Kasir: () => `<div class="prods">${found().map((b) => `<button data-act="add" data-v="${esc(b.sku)}" ${b.stok <= 0 ? "disabled" : ""}><b>${esc(b.nama)}</b><br>${rp(b.harga)}<br>Stok ${b.stok} ${esc(b.sat)} ${badge(b)}</button>`).join("") || "<p>Produk tidak ditemukan.</p>"}</div>`,
        Laporan: () => table(["Tanggal","Jenis","Barang","Jumlah","Total","Oleh"],
          report().map((t) => `<tr><td>${t.tgl} ${t.jam}</td><td>${t.jenis}</td><td>${esc(t.nama)}</td><td>${t.jenis === "Masuk" ? "+" : "−"}${t.qty}</td><td>${rp((Number(t.qty) || 0) * (Number(t.harga) || 0))}</td><td>${esc(t.oleh)}</td></tr>`).join("")),
      };

      function cartView() {
        const entries = Object.entries(cart || {}).filter(([s, n]) => Boolean(item(s)) && Number(n) > 0);
        const total = entries.reduce((a, [s, n]) => a + (Number(item(s)?.harga) || 0) * Number(n), 0);
        return `<h2>Keranjang (Barang Keluar)</h2>
          ${entries.map(([s, n]) => {
            const b = item(s);
            const qty = Number(n) || 0;
            const harga = Number(b?.harga) || 0;
            return `<div class="line"><div>${esc(b.nama)}<br><b>${rp(harga * qty)}</b></div><div class="row" style="flex-wrap:nowrap"><button data-act="min" data-v="${esc(s)}" aria-label="Kurangi">−</button>${qty}<button data-act="add" data-v="${esc(s)}" aria-label="Tambah">+</button></div></div>`;
          }).join("") || '<p style="padding:20px 0">Klik produk untuk memasukkannya ke keranjang.</p>'}
          <div class="line"><b>Total</b><b style="font-size:20px">${rp(total)}</b></div><br><button class="p" style="width:100%" data-act="pay" ${entries.length ? "" : "disabled"}>Simpan Transaksi</button>`;
      }

      function renderLogin() {
        $("#root").innerHTML = `<div class="login"><h1>BaliBelly</h1><p>Stok gudang dan kasir dalam satu tempat.</p><br><form class="card" id="lf"><label>Email<input type="email" name="email" required autocomplete="email"></label><label>Kata sandi<input type="password" name="p" required autocomplete="current-password"></label><button class="p" style="width:100%">Masuk</button></form></div>`;
        $("#lf").onsubmit = async (e) => {
          e.preventDefault();
          const btn = e.target.querySelector("button");
          if (btn) btn.disabled = true;
          try {
            const fd = new FormData(e.target);
            await api("login", { email: String(fd.get("email") || "").trim(), password: String(fd.get("p") || "") });
            location.reload();
          } catch (err) {
            toast(err.message || "Email atau kata sandi salah.");
          } finally {
            if (btn) btn.disabled = false;
          }
        };
      }

      function render() {
        if (!me) return renderLogin();
        const isOwn = owner();
        const menu = ["Dashboard","Data Barang","Kasir","Laporan","Pegawai"].filter((m) => isOwn || !["Dashboard","Laporan","Pegawai"].includes(m));
        if (!menu.includes(page)) page = "Data Barang";
        $("#root").innerHTML = `<div class="app"><aside><b>GudangKu</b>${menu.map((m) => `<button class="${m === page ? "on" : ""}" data-act="nav" data-v="${m}">${m === "Pegawai" ? "Kelola Pegawai" : m === "Kasir" ? "Kasir (POS)" : m}</button>`).join("")}</aside><main><header><h1>${page === "Pegawai" ? "Kelola Pegawai" : page}</h1><div class="row"><span>${esc(me.nama || me.email || "User")} (${esc(me.role || "Pegawai")})</span><button data-act="out">Keluar</button></div></header>${views[page]()}</main></div>`;
      }

      function itemForm(sku) {
        const existing = sku ? item(sku) : null;
        const b = existing || { sku: "", nama: "", kat: "", harga: 0, stok: 0, sat: "pcs" };
        const inp = (n, l, t = "text", x = "") => `<label>${l}<input name="${n}" type="${t}" value="${esc(b[n])}" required ${x}></label>`;
        $("#dlg").innerHTML = `<form id="bf"><h2>${existing ? "Edit barang" : "Tambah barang"}</h2>${inp("sku","Kode SKU","text",existing?"readonly":"")}${inp("nama","Nama")}${inp("kat","Kategori","text",'list="kl"')}<datalist id="kl">${cats().map((c) => `<option value="${esc(c)}">`).join("")}</datalist>${inp("harga","Harga (Rp)","number",'min="0"')}${inp("stok",existing?"Stok (ubah lewat Stok + / Kasir)":"Stok awal","number",existing?"readonly":'min="0" step="1"')}${inp("sat","Satuan")}<div class="row"><button class="p" type="submit">Simpan barang</button><button type="button" data-act="close">Batal</button></div></form>`;
        $("#dlg").showModal();
        $("#bf").onsubmit = async (e) => {
          e.preventDefault();
          const btn = e.target.querySelector('button[type="submit"]');
          if (btn) btn.disabled = true;
          try {
            const d = Object.fromEntries(new FormData(e.target));
            const payload = {
              id: existing?.id,
              sku: String(d.sku || "").trim().toUpperCase(),
              nama: String(d.nama || "").trim(),
              kat: String(d.kat || "Umum").trim() || "Umum",
              harga: Math.max(0, Math.round(Number(d.harga) || 0)),
              stok: Math.max(0, Math.floor(Number(d.stok) || 0)),
              sat: String(d.sat || "pcs").trim() || "pcs",
            };
            if (!existing && item(payload.sku)) return toast("Kode SKU sudah ada.");
            const res = await api(existing ? "update_product" : "add_product", payload);
            db = res.db; globalThis.db = db;
            $("#dlg").close(); render(); toast(existing ? "Barang diperbarui." : "Barang ditambahkan.");
          } catch (err) {
            toast(err.message);
          } finally {
            if (btn) btn.disabled = false;
          }
        };
      }

      function userForm(u = null) {
        $("#dlg").innerHTML = `<form id="uf">
          <h2>${u ? "Edit Pegawai" : "Tambah Pegawai"}</h2>
          <label>Nama<input name="name" type="text" value="${esc(u?.name || "")}" required></label>
          <label>Email<input name="email" type="email" value="${esc(u?.email || "")}" required></label>
          <label>Role
            <select name="role">
              <option value="Pegawai" ${(u?.role || "Pegawai") === "Pegawai" ? "selected" : ""}>Pegawai</option>
              <option value="Owner" ${u?.role === "Owner" ? "selected" : ""}>Owner</option>
            </select>
          </label>
          <label>Kata sandi ${u ? "(kosongkan jika tidak diubah)" : ""}<input name="password" type="password" minlength="6" ${u ? "" : "required"}></label>
          <div class="row"><button class="p" type="submit">Simpan</button><button type="button" data-act="close">Batal</button></div>
        </form>`;
        $("#dlg").showModal();
        $("#uf").onsubmit = async (e) => {
          e.preventDefault();
          const btn = e.target.querySelector('button[type="submit"]');
          if (btn) btn.disabled = true;
          try {
            const d = Object.fromEntries(new FormData(e.target));
            const payload = {
              id: u?.id,
              name: String(d.name || "").trim(),
              email: String(d.email || "").trim(),
              role: d.role === "Owner" ? "Owner" : "Pegawai",
              password: String(d.password || ""),
            };
            await api(u ? "update_user" : "create_user", payload);
            $("#dlg").close();
            toast(u ? "Data pegawai diperbarui." : "Pegawai ditambahkan.");
            await loadUsers(true);
          } catch (err) {
            toast(err.message);
          } finally {
            if (btn) btn.disabled = false;
          }
        };
      }

      function stockInForm(sku) {
        const b = item(sku);
        if (!b?.id) return;
        $("#dlg").innerHTML = `<form id="sf"><h2>Tambah Stok: ${esc(b.nama)}</h2>
          <p>Stok saat ini: <b>${b.stok} ${esc(b.sat)}</b></p>
          <label>Jumlah masuk<input name="qty" type="number" min="1" step="1" value="1" required></label>
          <label>Catatan<input name="note" type="text" value="Restock gudang"></label>
          <div class="row"><button class="p" type="submit">Simpan stok</button><button type="button" data-act="close">Batal</button></div>
        </form>`;
        $("#dlg").showModal();
        $("#sf").onsubmit = async (e) => {
          e.preventDefault();
          const btn = e.target.querySelector('button[type="submit"]');
          if (btn) btn.disabled = true;
          try {
            const fd = new FormData(e.target);
            const qty = Math.max(1, Math.floor(Number(fd.get("qty") || 0)));
            const note = String(fd.get("note") || "Restock gudang").trim();
            const res = await api("record_movement", { productId: b.id, jenis: "Masuk", qty, note });
            db = res.db; globalThis.db = db;
            $("#dlg").close(); render(); toast("Stok berhasil ditambahkan.");
          } catch (err) {
            toast(err.message);
          } finally {
            if (btn) btn.disabled = false;
          }
        };
      }

      function csv() {
        const cell = (v) => { v = String(v ?? ""); if (/^[=+\-@]/.test(v)) v = "'" + v; return '"' + v.replace(/"/g, '""') + '"'; };
        const data = "\ufeff" + [["ID","Tanggal","Jam","Jenis","SKU","Barang","Jumlah","Harga","Total","Oleh"], ...report().map((t) => [t.id,t.tgl,t.jam,t.jenis,t.sku,t.nama,t.qty,t.harga,(Number(t.qty)||0)*(Number(t.harga)||0),t.oleh])].map((r) => r.map(cell).join(",")).join("\r\n");
        const a = document.createElement("a");
        a.href = URL.createObjectURL(new Blob([data], { type: "text/csv" }));
        a.download = "laporan-stok-" + ago(0) + ".csv";
        a.click();
      }

      document.addEventListener("click", async (e) => {
        const t = e.target.closest("[data-act]");
        if (!t) return;
        const { act, v } = t.dataset;
        if (act === "out") { await api("logout").catch(() => {}); location.reload(); return; }
        if (act === "nav") { page = v; q = ""; kat = ""; api("save_ui", { page, tipe: "Keluar", cart: {} }); return render(); }
        if (act === "close") return $("#dlg").close();
        if (act === "form") return itemForm(v);
        if (act === "uadd" && owner()) return userForm(null);
        if (act === "urefresh" && owner()) return loadUsers(true);
        if (act === "uedit" && owner()) {
          const u = users.find((x) => String(x.id) === String(v));
          if (u) return userForm(u);
          return toast("Data pegawai tidak ditemukan.");
        }
        if (act === "udel" && owner()) {
          const u = users.find((x) => String(x.id) === String(v));
          if (!u) return;
          $("#dlg").innerHTML = `<h2>Hapus ${esc(u.email)}?</h2><p>Akun pegawai akan dihapus dari Supabase Auth.</p><br><div class="row"><button class="p" data-act="uyes" data-v="${esc(u.id)}">Hapus akun</button><button data-act="close">Batal</button></div>`;
          return $("#dlg").showModal();
        }
        if (act === "uyes" && owner()) {
          try {
            await api("delete_user", { id: v });
            $("#dlg").close();
            toast("Akun pegawai dihapus.");
            await loadUsers(true);
          } catch (err) {
            toast(err.message);
          }
        }
        if (act === "stock_in" && owner()) return stockInForm(v);
        if (act === "csv") return csv();
        if (act === "print") return window.print();
        if (act === "del" && owner()) {
          const b = item(v); if (!b) return;
          $("#dlg").innerHTML = `<h2>Hapus ${esc(b.nama)}?</h2><p>Data barang akan dihapus dari Supabase.</p><br><div class="row"><button class="p" data-act="yes" data-v="${esc(v)}">Hapus barang</button><button data-act="close">Batal</button></div>`;
          return $("#dlg").showModal();
        }
        if (act === "yes" && owner()) {
          const b = item(v); if (!b?.id) return;
          const res = await api("delete_product", { id: b.id });
          db = res.db; globalThis.db = db;
          delete cart[v];
          $("#dlg").close(); render(); toast("Barang dihapus.");
        }
        if (act === "add") {
          const b = item(v); if (!b) return;
          const n = (Number(cart[v]) || 0) + 1;
          if (n > b.stok) return toast("Jumlah melebihi stok tersedia.");
          cart[v] = n; $("#cart").innerHTML = cartView(); api("save_ui", { cart });
        }
        if (act === "min") {
          const n = (Number(cart[v]) || 0) - 1;
          if (n < 1) delete cart[v]; else cart[v] = n;
          $("#cart").innerHTML = cartView(); api("save_ui", { cart });
        }
        if (act === "pay") {
          if (t.disabled) return; t.disabled = true;
          try {
            const entries = Object.entries(cart).filter(([s, n]) => Boolean(item(s)) && Number(n) > 0);
            if (!entries.length) return;
            for (const [s, n] of entries) {
              const b = item(s); if (!b?.id) return toast(`Barang SKU ${s} tidak ditemukan.`);
              const res = await api("record_movement", { productId: b.id, jenis: "Keluar", qty: Number(n), note: "Penjualan kasir" });
              db = res.db; globalThis.db = db;
            }
            cart = {}; api("save_ui", { cart: {}, tipe: "Keluar" }); render();
            toast("Barang berhasil dikeluarkan, stok diperbarui.");
          } catch (err) {
            toast(err.message);
          } finally {
            if (t.isConnected) t.disabled = false;
          }
        }
      });

      document.addEventListener("input", (e) => {
        const { id, value } = e.target;
        if (id === "q") q = value;
        else if (id === "kat") kat = value;
        else if (["dari","ke","jenis"].includes(id)) f[id] = value;
        else return;
        const listEl = $("#list");
        if (listEl && lists[page]) listEl.innerHTML = lists[page]();
      });

      render();
    </script>
  </body>
</html>