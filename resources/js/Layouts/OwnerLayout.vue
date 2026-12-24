<script setup>
import { usePage, Link } from '@inertiajs/vue3';
import FlashMessage from '@/Components/FlashMessage.vue';
import SubscriptionBanner from '@/Components/SubscriptionBanner.vue';
import GraceModal from '@/Components/GraceModal.vue';
import LogoutConfirmDialog from '@/Components/LogoutConfirmDialog.vue';
import BrandMark from '@/Components/BrandMark.vue';
import { ref, computed, h, onMounted, onBeforeUnmount, defineComponent } from 'vue';
import { useLogoutConfirm } from '@/composables/useLogoutConfirm';
import { BUSINESS_TZ } from '@/support/date';

const page = usePage();
const { auth } = page.props;

// Sidebar starts open on desktop, closed on mobile. Toggled by the topbar
// hamburger at any screen size.
const isDesktop = typeof window !== 'undefined' && window.innerWidth >= 1024;
const sidebarOpen = ref(isDesktop);
const toggleSidebar = () => { sidebarOpen.value = !sidebarOpen.value; };

// On mobile the sidebar is an overlay, so close it after navigating.
// On desktop it stays open (push layout).
const handleNavClick = () => {
    if (typeof window !== 'undefined' && window.innerWidth < 1024) {
        sidebarOpen.value = false;
    }
};

// Collapsible nav groups (keyed by group label). Expanded by default.
const collapsedGroups = ref({});
const toggleGroup = (label) => {
    collapsedGroups.value[label] = !collapsedGroups.value[label];
};

// ── Centralised icon renderer ──────────────────────────────────────────────
// All sidebar SVG paths in one place. Arrays = multiple <path> elements.
const iconPaths = {
    home: [
        'M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z',
        'M9 22V12h6v10',
    ],
    folder:
        'M3 7v10a2 2 0 002 2h14a2 2 0 002-2V9a2 2 0 00-2-2h-6l-2-2H5a2 2 0 00-2 2z',
    cube: 'M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4',
    archive:
        'M5 8h14M5 8a2 2 0 110-4h14a2 2 0 110 4M5 8v10a2 2 0 002 2h10a2 2 0 002-2V8m-9 4h4',
    adjustments:
        'M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4',
    report:
        'M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
    receipt:
        'M9 14l6-6m-5.5.5h.01m4.99 5h.01M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16l3.5-2 3.5 2 3.5-2 3.5 2z',
    cash: 'M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z',
    tag: 'M7 7h.01M7 3h5a1.99 1.99 0 011.414.586l7 7a2 2 0 010 2.828l-5 5a2 2 0 01-2.828 0l-7-7A1.99 1.99 0 013 10V5a2 2 0 012-2z',
    'credit-card':
        'M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z',
    'office-building': [
        'M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5',
        'M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4',
    ],
    sparkles:
        'M5 3v4M3 5h4M6 17v4m-2-2h4m5-16l2.286 6.857L19 12l-3.714 2.143L13 21l-2.286-6.857L7 12l3.714-2.143L13 5z',
    clipboard:
        'M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4',
    'trending-up': 'M13 7h8m0 0v8m0-8l-8 8-4-4-6 6',
    cog: [
        'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z',
        'M15 12a3 3 0 11-6 0 3 3 0 016 0z',
    ],
    key: 'M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z',
    cart: 'M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z',
    logout: 'M17 16l4-4m0 0l-4-4m4 4H7m6 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h4a3 3 0 013 3v1',
};

const NavIcon = defineComponent({
    props: { name: { type: String, required: true } },
    setup(props) {
        return () => {
            const raw = iconPaths[props.name] ?? iconPaths.home;
            const paths = Array.isArray(raw) ? raw : [raw];
            return h(
                'svg',
                {
                    class: 'w-4 h-4 flex-shrink-0',
                    fill: 'none',
                    stroke: 'currentColor',
                    viewBox: '0 0 24 24',
                    'aria-hidden': 'true',
                },
                paths.map((d) =>
                    h('path', {
                        'stroke-linecap': 'round',
                        'stroke-linejoin': 'round',
                        'stroke-width': '2',
                        d,
                    }),
                ),
            );
        };
    },
});

// ── Navigation ─────────────────────────────────────────────────────────────
// Each item carries either `perm` (spatie module permission) or `ownerOnly`
// (routes still gated by role:owner). Owner sees everything; staff only sees
// items whose permission they hold (Keputusan A: shared filtered sidebar).
//
// A third key, `feature`, gates on a tenant capability flag rather than on the
// user: it answers "does this outlet have the feature?" instead of "is this
// person allowed?". Both can appear on the same item — they are independent
// questions and each must answer yes.
const sidebarGroups = [
    {
        label: null,
        items: [
            { name: 'Beranda', href: '/owner/dashboard', icon: 'home', ownerOnly: true },
            { name: 'Antrian Dapur', href: '/cashier/queue', icon: 'clipboard', feature: 'kitchen_queue' },
        ],
    },
    {
        label: 'Atur Menu',
        items: [
            { name: 'Kategori', href: '/owner/categories', icon: 'folder', perm: 'products' },
            { name: 'Produk', href: '/owner/products', icon: 'cube', perm: 'products' },
            { name: 'Stok', href: '/owner/stock', icon: 'archive', perm: 'stock' },
            { name: 'Modifier', href: '/owner/modifiers', icon: 'adjustments', perm: 'products' },
        ],
    },
    // Tempat owner MENYUSUN cara berjualan, bukan tempat ia membaca hasilnya
    // ([BL-085]). Ketiganya menulis aturan yang berlaku ke depan — "Saran Jual"
    // ikut ke sini meski ia laporan, karena ia laporan TENTANG dua di bawahnya
    // dan memisahkannya berarti owner membaca hasil di satu grup lalu
    // membetulkan sebabnya di grup lain.
    {
        label: 'Penjualan & Promosi',
        items: [
            { name: 'Saran Jual', href: '/owner/reports/upsell', icon: 'sparkles', perm: 'reports' },
            { name: 'Aturan Saran Jual', href: '/owner/upsell-rules', icon: 'adjustments', ownerOnly: true },
            { name: 'Aturan Diskon', href: '/owner/discount-rules', icon: 'tag', ownerOnly: true },
            { name: 'Paket Hemat', href: '/owner/bundle-rules', icon: 'cube', ownerOnly: true },
        ],
    },
    {
        label: 'Keuangan',
        items: [
            { name: 'Laporan Harian', href: '/owner/reports/daily', icon: 'report', perm: 'reports' },
            { name: 'Laporan Bulanan', href: '/owner/reports/monthly', icon: 'trending-up', perm: 'reports' },
            { name: 'Transaksi', href: '/owner/transactions', icon: 'receipt', perm: 'reports' },
            { name: 'Sesi Kas', href: '/owner/cash-drawers', icon: 'cash', perm: 'reports' },
            { name: 'Koreksi Offline', href: '/owner/offline-review', icon: 'archive', ownerOnly: true },
            { name: 'Pembayaran', href: '/owner/payment-methods', icon: 'credit-card', perm: 'payment_methods' },
            { name: 'AI Analysis', href: '/owner/ai-analysis', icon: 'sparkles', perm: 'ai_analysis' },
        ],
    },
    {
        label: 'Tim & Akses',
        items: [
            { name: 'Staf', href: '/owner/staff', icon: 'office-building', ownerOnly: true },
            { name: 'Role', href: '/owner/roles', icon: 'adjustments', ownerOnly: true },
        ],
    },
    {
        label: 'Pengaturan',
        items: [
            // Tiga halaman, bukan satu "Profil Usaha" yang memuat lima urusan
            // sekaligus ([BL-039]). Namanya pun ikut diperbaiki: yang dulu
            // disebut profil sebagian besar bukan profil.
            { name: 'Profil & Merek', href: '/owner/settings', icon: 'office-building', ownerOnly: true },
            { name: 'Cara Kerja Sistem', href: '/owner/settings/operations', icon: 'cog', ownerOnly: true },
            { name: 'Integrasi & Kredensial', href: '/owner/settings/integrations', icon: 'key', ownerOnly: true },
            // Rutenya sendiri TIDAK digerbang role:owner — halaman langganan
            // sengaja terbuka untuk semua pengguna tenant, karena begitu tenant
            // ditangguhkan setiap halaman lain mengarah ke sana dan kasir yang
            // sedang bekerja tidak boleh mendarat di 403. Yang `ownerOnly` di
            // sini hanya PINTU MASUK tetapnya: tagihan adalah urusan owner
            // dengan penyedia layanan, bukan bagian dari pekerjaan kasir.
            { name: 'Langganan & Tagihan', href: '/langganan', icon: 'credit-card', ownerOnly: true },
        ],
    },
];

// Permission gate mirrored from the backend. Owner carries ['*'].
const isOwner = computed(() => auth.user?.role === 'owner');
const can = (perm) =>
    auth.user?.permissions?.includes('*') || auth.user?.permissions?.includes(perm);
// Tenant capability flags, shared from HandleInertiaRequests.
const hasFeature = (feature) => auth.tenant?.features?.[feature] === true;
const canShowItem = (item) => {
    if (item.feature && !hasFeature(item.feature)) return false;
    if (item.ownerOnly) return isOwner.value;
    if (!item.perm) return true;
    return can(item.perm);
};

// Groups/items filtered to what the current user may open.
const visibleGroups = computed(() =>
    sidebarGroups
        .map((g) => ({ ...g, items: g.items.filter(canShowItem) }))
        .filter((g) => g.items.length),
);

// ── Keadaan ditangguhkan ───────────────────────────────────────────────────
// EnsureSubscriptionActive hanya meloloskan `billing.*` dan `logout`; sisanya
// diarahkan balik ke halaman langganan. Jadi di keadaan ini sidebar penuh
// tautan yang semuanya bermuara ke satu halaman yang sama. Item-nya tetap
// ditampilkan — menyembunyikannya membuat aplikasi tampak menyusut, bukan
// terkunci — tapi dirender mati supaya tidak ada klik yang berakhir memantul.
const isSuspended = computed(() => auth.tenant?.is_suspended === true);

// ── Merek di kepala sidebar ────────────────────────────────────────────────
// Nama TOKO, bukan nama produk ([BL-084]). Cadangannya `SAPI POS` dan bukan
// string kosong: shell ini juga dirender sesaat sebelum props tenant sampai,
// dan kepala sidebar yang kosong terbaca sebagai halaman rusak. Pola dan
// cadangannya sengaja sama persis dengan `CashierTopbar.vue` — dua permukaan
// yang menjawab pertanyaan sama ("saya sedang di toko mana") tidak boleh
// menjawabnya dengan dua cara.
const tenantName = computed(() => auth.tenant?.name || 'SAPI POS');
// Logo usaha bila pemiliknya sudah mengunggahnya di Profil & Merek. Kalau
// belum, BrandMark jatuh kembali ke inisial nama toko — glyph `S` di sebelah
// "Kopi Nusantara" akan terbaca sebagai merek yang salah, jadi inisialnya ikut
// nama toko, bukan nama produk.
const tenantLogo = computed(() => auth.tenant?.logo_url ?? null);
const isLocked = (item) => isSuspended.value && item.href !== '/langganan';

// Tautan yang jadi awalan tautan lain di sidebar — `/owner/settings` terhadap
// `/owner/settings/operations` ([BL-039]). Untuk yang seperti ini `startsWith`
// menyalakan induk DAN anaknya sekaligus, dan breadcrumb mengambil yang pertama
// ketemu, yaitu yang salah. Daftarnya diturunkan dari sidebar itu sendiri,
// bukan ditulis tangan, supaya halaman bersarang berikutnya tidak mengulang
// bug yang sama diam-diam.
const parentHrefs = new Set(
    sidebarGroups.flatMap((group) => group.items).flatMap((item, _, all) =>
        all.some((other) => other.href !== item.href && other.href.startsWith(`${item.href}/`))
            ? [item.href]
            : [],
    ),
);

const isActive = (href) => {
    const url = page.url;
    if (href === '/owner/dashboard' || parentHrefs.has(href)) return url === href;
    return url.startsWith(href);
};

// Derives the current section + page name from the active nav item.
const breadcrumb = computed(() => {
    for (const group of sidebarGroups) {
        for (const item of group.items) {
            if (isActive(item.href)) return { group: group.label, name: item.name };
        }
    }
    return { group: null, name: 'Beranda' };
});

const todayLabel = computed(() =>
    new Date().toLocaleDateString('id-ID', {
        timeZone: BUSINESS_TZ,
        weekday: 'long',
        day: 'numeric',
        month: 'long',
        year: 'numeric',
    }),
);

const userInitial = computed(() =>
    auth.user?.name?.charAt(0)?.toUpperCase() ?? 'U',
);

const roleLabel = computed(() => {
    const map = { owner: 'Pemilik', cashier: 'Kasir', admin: 'Admin' };
    return map[auth.user?.role] ?? auth.user?.role ?? '';
});

// ── Menu akun di topbar ────────────────────────────────────────────────────
// Nama pengguna, tautan ke kasir, dan tombol keluar tinggal di SATU tempat di
// sini, bukan tersebar antara kaki sidebar dan topbar. Pola dan markupnya
// sengaja kembar dengan dropdown di `CashierTopbar.vue`: kedua cangkang
// menjawab pertanyaan yang sama ("saya login sebagai siapa, dan ke mana lagi
// saya bisa pergi"), jadi jawabannya tidak boleh berbeda bentuk. Sebagai bonus,
// mode rel (sidebar tertutup) tidak lagi menyembunyikan tombol keluar.
const userName = computed(() => auth.user?.name ?? '');
const userEmail = computed(() => auth.user?.email ?? '');

const dropdownOpen = ref(false);
const dropdownRef = ref(null);

const toggleDropdown = () => { dropdownOpen.value = !dropdownOpen.value; };

const handleClickOutside = (e) => {
    if (dropdownRef.value && !dropdownRef.value.contains(e.target)) {
        dropdownOpen.value = false;
    }
};

onMounted(() => document.addEventListener('mousedown', handleClickOutside));
onBeforeUnmount(() => document.removeEventListener('mousedown', handleClickOutside));

// Ditanya dulu, sama seperti di cangkang kasir. Owner memakai perangkat yang
// sama dengan kasirnya, jadi cache miliknya juga ikut dibersihkan — itu
// terjadi di dalam aksi yang sudah dijawab.
const { requestLogout } = useLogoutConfirm();

const logout = () => requestLogout({
    title: 'Keluar dari akun?',
    message: 'Katalog yang tersimpan di perangkat ini akan dihapus. Penjualan offline yang belum terkirim tetap aman dan terkirim setelah Anda login lagi.',
});
</script>

<template>
    <div class="h-screen overflow-hidden bg-background lg:flex">

        <!-- Mobile backdrop -->
        <Transition
            enter-active-class="transition-opacity duration-200 ease-out"
            enter-from-class="opacity-0"
            enter-to-class="opacity-100"
            leave-active-class="transition-opacity duration-150 ease-in"
            leave-from-class="opacity-100"
            leave-to-class="opacity-0"
        >
            <div
                v-if="sidebarOpen"
                class="fixed inset-0 z-40 bg-black/30 lg:hidden"
                aria-hidden="true"
                @click="sidebarOpen = false"
            />
        </Transition>

        <!-- ── Sidebar ──────────────────────────────────────────────────── -->
        <aside
            id="main-sidebar"
            :class="[
                'fixed inset-y-0 left-0 z-50 w-64 bg-card border-r border-border flex flex-col overflow-hidden',
                'transition-[transform,width] lg:static lg:inset-0 lg:shrink-0 lg:h-screen',
                sidebarOpen
                    ? 'translate-x-0 shadow-lg lg:translate-x-0 lg:w-64 lg:shadow-none'
                    : '-translate-x-full lg:translate-x-0 lg:w-14',
            ]"
            :style="{ transitionDuration: '240ms', transitionTimingFunction: 'cubic-bezier(0.25, 1, 0.5, 1)' }"
            aria-label="Sidebar navigasi"
        >
            <!-- Brand mark -->
            <div
                class="flex items-center h-14 border-b border-border flex-shrink-0 transition-[padding,justify-content] duration-[240ms]"
                :class="sidebarOpen ? 'justify-between px-4' : 'justify-center px-0'"
            >
                <div class="flex items-center gap-2.5">
                    <!-- Logo usaha, atau inisialnya bila belum diunggah (always visible) -->
                    <BrandMark
                        :src="tenantLogo"
                        :name="tenantName"
                        class="w-7 h-7 rounded-lg text-[11px]"
                    />
                    <!-- Store name — hidden in icon-only rail mode ([BL-084]) -->
                    <span
                        v-show="sidebarOpen"
                        :title="tenantName"
                        class="text-[1.0625rem] font-bold text-brand tracking-tight select-none truncate max-w-[10.5rem]"
                    >{{ tenantName }}</span>
                </div>

                <!-- Close button — hidden in icon-only rail mode -->
                <button
                    v-show="sidebarOpen"
                    @click="sidebarOpen = false"
                    class="w-7 h-7 flex items-center justify-center rounded-md text-muted-foreground hover:text-foreground hover:bg-muted transition-colors duration-150 flex-shrink-0"
                    aria-label="Tutup sidebar"
                >
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>

            <!-- Nav items -->
            <nav class="flex-1 overflow-y-auto py-3 px-3 scrollbar-sidebar" aria-label="Navigasi utama">
                <p
                    v-if="isSuspended && sidebarOpen"
                    class="mb-2 rounded-md border border-destructive/40 bg-destructive/10 px-3 py-2 text-[11px] leading-relaxed text-foreground"
                >
                    Akses ditangguhkan. Hanya halaman langganan yang masih terbuka.
                </p>

                <template v-for="(group, gIdx) in visibleGroups" :key="gIdx">
                    <!-- Group label — collapsible toggle; hidden in icon-only rail mode -->
                    <button
                        v-if="group.label && sidebarOpen"
                        type="button"
                        @click="toggleGroup(group.label)"
                        class="w-full flex items-center justify-between px-3 pb-1 text-[11px] font-semibold uppercase tracking-[0.07em] text-muted-foreground hover:text-foreground transition-colors duration-150 select-none"
                        :class="gIdx === 0 ? 'pt-2' : 'pt-5'"
                        :aria-expanded="!collapsedGroups[group.label]"
                    >
                        <span>{{ group.label }}</span>
                        <svg
                            class="w-3.5 h-3.5 transition-transform duration-200"
                            :class="collapsedGroups[group.label] ? '-rotate-90' : ''"
                            fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"
                        >
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>

                    <!-- Group items — collapse only when sidebar is open; always visible in icon-only rail -->
                    <div
                        class="overflow-hidden transition-[max-height] duration-200 ease-in-out"
                        :class="group.label && collapsedGroups[group.label] && sidebarOpen ? 'max-h-0' : 'max-h-96'"
                    >
                        <component
                            :is="isLocked(item) ? 'span' : Link"
                            v-for="item in group.items"
                            :key="item.href"
                            :href="isLocked(item) ? undefined : item.href"
                            :aria-disabled="isLocked(item) ? 'true' : undefined"
                            @click="isLocked(item) ? undefined : handleNavClick()"
                            :title="isLocked(item)
                                ? `${item.name} — terkunci selama langganan ditangguhkan`
                                : (!sidebarOpen ? item.name : undefined)"
                            :class="[
                                'flex items-center rounded-md text-sm transition-colors duration-150 mb-0.5 h-9',
                                sidebarOpen ? 'gap-2.5 px-3' : 'justify-center px-0',
                                isLocked(item)
                                    ? 'text-muted-foreground/40 font-normal cursor-not-allowed select-none'
                                    : isActive(item.href)
                                        ? 'bg-primary/10 text-primary font-medium'
                                        : 'text-foreground/60 font-normal hover:bg-muted hover:text-foreground',
                            ]"
                        >
                            <NavIcon :name="item.icon" />
                            <span v-show="sidebarOpen" class="whitespace-nowrap">{{ item.name }}</span>
                        </component>
                    </div>
                </template>
            </nav>
        </aside>

        <!-- ── Main area ─────────────────────────────────────────────────── -->
        <div class="lg:flex-1 lg:min-w-0 flex flex-col h-screen overflow-hidden">

            <!-- Top bar -->
            <header class="relative z-30 bg-card border-b border-border shadow-[0_1px_2px_0_rgba(0,0,0,0.05)] flex-shrink-0">
                <div class="flex items-center justify-between h-14 px-4 sm:px-5">

                    <!-- Left: hamburger + page title -->
                    <div class="flex items-center gap-3 min-w-0">
                        <button
                            @click="toggleSidebar"
                            class="w-8 h-8 flex items-center justify-center rounded-md text-muted-foreground hover:text-foreground hover:bg-muted transition-colors duration-150 flex-shrink-0"
                            aria-label="Buka/tutup sidebar"
                            :aria-expanded="sidebarOpen"
                            aria-controls="main-sidebar"
                        >
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16"/>
                            </svg>
                        </button>
                        <nav class="flex items-center gap-1.5 min-w-0" aria-label="Breadcrumb">
                            <template v-if="breadcrumb.group">
                                <span class="hidden sm:inline text-sm text-muted-foreground truncate">{{ breadcrumb.group }}</span>
                                <span class="hidden sm:inline text-muted-foreground/50" aria-hidden="true">&rsaquo;</span>
                            </template>
                            <h1 class="text-sm font-semibold text-foreground truncate">{{ breadcrumb.name }}</h1>
                        </nav>
                    </div>

                    <!-- Right: date + menu akun -->
                    <div class="flex items-center gap-3 flex-shrink-0">
                        <span class="hidden md:block text-xs text-muted-foreground">{{ todayLabel }}</span>

                        <!-- Menu akun — kembar dengan dropdown di CashierTopbar -->
                        <div ref="dropdownRef" class="relative">
                            <button
                                @click="toggleDropdown"
                                :class="[
                                    'inline-flex items-center gap-1.5 px-2 sm:px-3 h-8 text-xs font-medium rounded-md border transition-colors duration-150',
                                    dropdownOpen ? 'bg-muted border-border text-foreground' : 'border-border text-foreground/60 hover:bg-muted hover:text-foreground',
                                ]"
                                :aria-expanded="dropdownOpen"
                                aria-haspopup="true"
                                aria-label="Menu akun"
                            >
                                <span class="w-6 h-6 rounded-full bg-primary/10 flex items-center justify-center flex-shrink-0" aria-hidden="true">
                                    <span class="text-primary text-xs font-semibold leading-none select-none">{{ userInitial }}</span>
                                </span>
                                <span class="hidden sm:inline max-w-[120px] truncate">{{ userName }}</span>
                                <svg
                                    class="w-3.5 h-3.5 text-muted-foreground flex-shrink-0 transition-transform duration-150"
                                    :class="{ 'rotate-180': dropdownOpen }"
                                    fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"
                                >
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                                </svg>
                            </button>

                            <Transition
                                enter-active-class="transition duration-100 ease-out"
                                enter-from-class="opacity-0 scale-95"
                                enter-to-class="opacity-100 scale-100"
                                leave-active-class="transition duration-75 ease-in"
                                leave-from-class="opacity-100 scale-100"
                                leave-to-class="opacity-0 scale-95"
                            >
                                <div
                                    v-if="dropdownOpen"
                                    class="absolute right-0 top-full mt-1.5 w-56 bg-card border border-border rounded-lg shadow-lg z-50 overflow-hidden origin-top-right"
                                    role="menu"
                                >
                                    <!-- Akun yang sedang login -->
                                    <div class="px-3 py-2.5 border-b border-border">
                                        <p class="text-sm font-medium text-foreground truncate">{{ userName }}</p>
                                        <p v-if="userEmail" class="text-xs text-muted-foreground truncate mt-0.5">{{ userEmail }}</p>
                                        <p class="text-[11px] text-muted-foreground mt-0.5">{{ roleLabel }}</p>
                                    </div>

                                    <!--
                                        Selama ditangguhkan setiap rute selain
                                        langganan memantul balik, jadi pintunya
                                        disembunyikan — tapi tombol keluar di
                                        bawah tetap ada.
                                    -->
                                    <Link
                                        v-if="!isSuspended"
                                        href="/cashier/pos"
                                        class="w-full text-left px-3 py-2 text-sm text-foreground/80 hover:bg-muted flex items-center gap-2 transition-colors duration-150"
                                        role="menuitem"
                                        @click="dropdownOpen = false"
                                    >
                                        <NavIcon name="cart" />
                                        Buka Kasir
                                    </Link>

                                    <button
                                        @click="logout"
                                        class="w-full text-left px-3 py-2 text-sm text-destructive hover:bg-destructive/10 flex items-center gap-2 transition-colors duration-150"
                                        role="menuitem"
                                    >
                                        <NavIcon name="logout" />
                                        Keluar
                                    </button>
                                </div>
                            </Transition>
                        </div>
                    </div>
                </div>
            </header>

            <!--
                Di luar <main>, tepat di bawah topbar: <main> yang menggulir,
                dan peringatan yang ikut tergulir keluar layar adalah peringatan
                yang tidak dibaca siapa pun ([BL-045]).
            -->
            <SubscriptionBanner />
            <GraceModal />

            <FlashMessage />
            <LogoutConfirmDialog />

            <main class="flex-1 overflow-y-auto p-4 sm:p-6 lg:p-7 scrollbar-main">
                <slot />
            </main>
        </div>
    </div>
</template>
