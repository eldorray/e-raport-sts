/**
 * Pencarian untuk semua <select> tunggal.
 *
 * <select> asli tetap dipakai apa adanya (tampilan, nilai, validasi, x-model, onchange);
 * yang diganti hanya daftar pilihannya: satu panel berisi kotak cari dipakai bersama.
 * Karena memakai delegasi event di document, select yang muncul belakangan
 * (modal, baris baru, Alpine) ikut tanpa inisialisasi apa pun.
 *
 * Kecualikan sebuah select dengan atribut `data-tanpa-cari`.
 */

const TOMBOL_BUKA = new Set(['Enter', ' ', 'ArrowDown', 'ArrowUp']);
const LAYAR_SEMPIT = '(max-width: 639px)';

let panel = null;
let kotak = null;
let daftar = null;
let kosong = null;
let selectAktif = null;
let butir = [];
let indeksAktif = -1;

function selectDari(target) {
    const select = target instanceof Element ? target.closest('select') : null;

    if (!select || select.multiple || select.size > 1 || select.disabled || select.hasAttribute('data-tanpa-cari')) {
        return null;
    }

    return select;
}

function terbuka() {
    return panel !== null && !panel.hidden;
}

function buatPanel() {
    panel = document.createElement('div');
    panel.className = 'cari-dropdown';
    panel.hidden = true;

    kotak = document.createElement('input');
    kotak.type = 'search';
    kotak.autocomplete = 'off';
    kotak.spellcheck = false;
    kotak.setAttribute('role', 'combobox');
    kotak.setAttribute('aria-expanded', 'true');
    kotak.setAttribute('aria-autocomplete', 'list');
    kotak.setAttribute('aria-controls', 'cari-dropdown-daftar');

    daftar = document.createElement('div');
    daftar.id = 'cari-dropdown-daftar';
    daftar.setAttribute('role', 'listbox');

    kosong = document.createElement('p');
    kosong.className = 'kosong';
    kosong.textContent = 'Tidak ada hasil';
    kosong.hidden = true;

    panel.append(kotak, daftar, kosong);
    document.body.append(panel);

    kotak.addEventListener('input', saring);
    kotak.addEventListener('keydown', tombolDiKotak);
    daftar.addEventListener('mouseover', (event) => {
        const el = event.target.closest('[role="option"]');
        if (el) tandai(butir.indexOf(el));
    });
    // Panel berada di <body>, di luar modal: hentikan klik agar @click.outside milik modal tidak ikut menutupnya.
    panel.addEventListener('click', (event) => {
        event.stopPropagation();
        const el = event.target.closest('[role="option"]');
        if (el) pilih(butir.indexOf(el));
    });
}

function buka(select) {
    if (!panel) buatPanel();

    selectAktif = select;
    indeksAktif = -1;

    const label = select.labels?.[0]?.textContent.replace(/\*/g, '').trim() || select.getAttribute('aria-label') || '';
    kotak.placeholder = label ? `Cari ${label}…` : 'Cari…';
    kotak.setAttribute('aria-label', kotak.placeholder);
    kotak.value = '';

    butir = Array.from(select.options, (opsi, indeks) => {
        const el = document.createElement('div');
        el.id = `cari-dropdown-butir-${indeks}`;
        el.setAttribute('role', 'option');
        el.setAttribute('aria-selected', String(opsi.selected));
        if (opsi.disabled) el.setAttribute('aria-disabled', 'true');
        el.textContent = opsi.textContent.trim(); // textContent: teks opsi tidak pernah dirender sebagai HTML

        return el;
    });
    daftar.replaceChildren(...butir);

    panel.hidden = false;
    saring();
    tandai(select.selectedIndex);
    kotak.focus({ preventScroll: true });
}

function tutup(fokusKembali) {
    if (!terbuka()) return;

    const select = selectAktif;
    panel.hidden = true;
    selectAktif = null;
    butir = [];

    if (fokusKembali) select.focus({ preventScroll: true });
}

function saring() {
    const kata = kotak.value.trim().toLowerCase();
    let pertama = -1;

    butir.forEach((el, indeks) => {
        el.hidden = !el.textContent.toLowerCase().includes(kata);
        if (pertama < 0 && !el.hidden && !el.hasAttribute('aria-disabled')) pertama = indeks;
    });

    kosong.hidden = butir.some((el) => !el.hidden);
    tandai(pertama);
    tempatkan();
}

function tandai(indeks) {
    butir[indeksAktif]?.classList.remove('aktif');
    indeksAktif = butir[indeks] && !butir[indeks].hidden ? indeks : -1;

    const el = butir[indeksAktif];
    el?.classList.add('aktif');
    el?.scrollIntoView({ block: 'nearest' });

    if (el) kotak.setAttribute('aria-activedescendant', el.id);
    else kotak.removeAttribute('aria-activedescendant');
}

function geser(arah) {
    for (let i = indeksAktif + arah; i >= 0 && i < butir.length; i += arah) {
        if (!butir[i].hidden && !butir[i].hasAttribute('aria-disabled')) {
            tandai(i);

            return;
        }
    }
}

function pilih(indeks) {
    const opsi = selectAktif?.options[indeks];
    if (!opsi || opsi.disabled) return;

    const select = selectAktif;
    const berubah = select.selectedIndex !== indeks;
    tutup(true);

    if (berubah) {
        select.selectedIndex = indeks;
        // Sama seperti pilihan asli: memicu x-model, @change, dan onchange="this.form.submit()".
        select.dispatchEvent(new Event('input', { bubbles: true }));
        select.dispatchEvent(new Event('change', { bubbles: true }));
    }
}

function tempatkan() {
    if (!terbuka()) return;

    // Di layar sempit panel menempel di atas layar lewat CSS, supaya tidak tertutup keyboard.
    if (window.matchMedia(LAYAR_SEMPIT).matches) {
        panel.removeAttribute('style');

        return;
    }

    const kotakSelect = selectAktif.getBoundingClientRect();
    const lebar = Math.max(kotakSelect.width, 224);
    const tinggi = panel.offsetHeight;
    const ruangBawah = window.innerHeight - kotakSelect.bottom;
    const keAtas = ruangBawah < tinggi + 8 && kotakSelect.top > ruangBawah;

    panel.style.width = `${lebar}px`;
    panel.style.left = `${Math.max(8, Math.min(kotakSelect.left, window.innerWidth - lebar - 8))}px`;
    panel.style.top = `${Math.max(8, keAtas ? kotakSelect.top - tinggi - 4 : kotakSelect.bottom + 4)}px`;
}

function tombolDiKotak(event) {
    switch (event.key) {
        case 'ArrowDown':
        case 'ArrowUp':
            event.preventDefault();
            geser(event.key === 'ArrowDown' ? 1 : -1);
            break;
        case 'Enter':
            event.preventDefault(); // jangan sampai mengirim form
            pilih(indeksAktif);
            break;
        case 'Escape':
            event.preventDefault();
            event.stopPropagation(); // jangan ikut menutup modal di belakangnya
            tutup(true);
            break;
        case 'Tab':
            tutup(true); // fokus kembali ke select, lalu Tab berlanjut dari sana
            break;
    }
}

function tekan(event) {
    // Sentuhan yang sedang menggulir halaman tidak bisa dibatalkan: bukan ketukan.
    if (!event.cancelable || (event.type === 'mousedown' && event.button !== 0)) return;
    if (terbuka() && panel.contains(event.target)) return;

    const select = selectDari(event.target);
    const sama = select !== null && select === selectAktif;

    tutup(false);

    if (select) {
        event.preventDefault(); // cegah daftar bawaan peramban terbuka
        if (!sama) buka(select);
    }
}

document.addEventListener('mousedown', tekan, true);
document.addEventListener('touchend', tekan, { capture: true, passive: false });

document.addEventListener(
    'keydown',
    (event) => {
        if (event.target instanceof HTMLSelectElement && TOMBOL_BUKA.has(event.key) && selectDari(event.target)) {
            event.preventDefault();
            buka(event.target);
        }
    },
    true,
);

window.addEventListener('resize', tempatkan);
document.addEventListener('scroll', tempatkan, true);
