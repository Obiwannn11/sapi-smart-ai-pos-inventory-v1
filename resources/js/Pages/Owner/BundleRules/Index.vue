<script setup>
/**
 * Paket Hemat ([BL-103]).
 *
 * Owner menulis HARGA PAKET, bukan persen: itulah angka yang ia ucapkan ke
 * pelanggan. Yang turun di struk adalah harga barang pasangannya.
 *
 * Paket di bawah batas untung boleh, asal disetujui dengan sadar. Bila batasnya
 * kemudian naik melewati yang disetujui, kasir memakai batas itu sampai owner
 * menyetujui ulang dari daftar ini, dan barisnya mengatakannya terang-terangan.
 */
import { ref, computed, watch } from 'vue';
import { Deferred, useForm, Head } from '@inertiajs/vue3';
import OwnerLayout from '@/Layouts/OwnerLayout.vue';
import ConfirmDialog from '@/Components/ConfirmDialog.vue';
import SkeletonTable from '@/Components/Skeleton/SkeletonTable.vue';
import SelectDropdown from '@/Components/SelectDropdown.vue';
import DatePicker from '@/Components/DatePicker.vue';
import Checkbox from '@/Components/Checkbox.vue';

defineOptions({ layout: OwnerLayout });

const props = defineProps({
    minMarginPercent: { type: Number, default: 10 },
    // Ditunda ([BL-037]) — null selama datanya masih dimuat.
    rules: { type: Array, default: null },
    variants: { type: Array, default: null },
});

const formatRupiah = (value) =>
    value === null || value === undefined ? '—' : 'Rp ' + Number(value).toLocaleString('id-ID');

const REASON_LABELS = {
    expired: 'Barang pasangan kedaluwarsa',
    exceeds_partner: 'Potongan melebihi harga pasangan',
    no_saving: 'Tidak menghemat lagi',
    unknown_cost: 'Modal belum diisi, perlu disetujui',
    floor_absorbed: 'Habis dimakan batas untung',
};

const STATUS_TONES = {
    quiet: 'bg-muted text-muted-foreground',
    blocked: 'bg-warning/15 text-warning-foreground',
    live: 'bg-success/10 text-success',
};

const statusOf = (rule) => {
    if (rule.schedule !== 'Masih berlaku') return { label: rule.schedule, tone: 'quiet' };
    if (rule.missing) return { label: 'Barangnya tidak dijual lagi', tone: 'blocked' };
    if (rule.effective.reason) return { label: REASON_LABELS[rule.effective.reason] ?? 'Tidak berlaku', tone: 'blocked' };
    if (rule.effective.needs_reconfirm) return { label: 'Perlu disetujui ulang', tone: 'blocked' };
    if (rule.own_price <= rule.effective.price) return { label: 'Kalah dari diskon barangnya', tone: 'quiet' };
    if (rule.out_of_stock) return { label: 'Stok habis', tone: 'blocked' };

    return { label: 'Berlaku di kasir', tone: 'live' };
};

const ruleCounts = computed(() => {
    if (!props.rules) return null;

    const live = props.rules.filter((rule) => statusOf(rule).tone === 'live').length;

    return { live, dormant: props.rules.length - live };
});

const variantOptions = computed(() =>
    (props.variants ?? []).map((variant) => ({ value: variant.id, label: variant.label }))
);

// --- Form ---
const showForm = ref(false);
const editingId = ref(null);

const form = useForm({
    trigger_variant_id: '',
    partner_variant_id: '',
    bundle_price: '',
    note: '',
    starts_on: '',
    ends_on: '',
    is_active: true,
    confirm_below_floor: false,
});

const findVariant = (id) => (props.variants ?? []).find((variant) => variant.id === id) ?? null;

/** Pratinjau untuk memandu; server yang memutuskan. */
const preview = computed(() => {
    const trigger = findVariant(form.trigger_variant_id);
    const partner = findVariant(form.partner_variant_id);

    if (!trigger || !partner || !form.bundle_price) return null;

    const rest = Number(form.bundle_price) - trigger.price;
    const price = rest < 0 ? rest : Math.ceil(rest / 500) * 500;
    const valid = price >= 0 && price < partner.price;

    return {
        separate: trigger.price + partner.price,
        partnerPrice: partner.price,
        price,
        saving: partner.price - price,
        total: trigger.price + price,
        floor: partner.floor,
        tooDeep: price < 0,
        minimum: trigger.price,
        noSaving: price >= partner.price,
        needsApproval: valid && (partner.floor === null || price < partner.floor),
        gap: partner.floor === null ? null : partner.floor - price,
    };
});

// Persetujuan melekat pada harga yang sedang dilihat owner. Begitu barang atau
// harganya diganti, yang disetujui bukan lagi hal yang sama.
watch(
    () => [form.trigger_variant_id, form.partner_variant_id, form.bundle_price],
    () => { form.confirm_below_floor = false; },
);

const canSubmit = computed(() =>
    !form.processing
    && !(preview.value && (preview.value.tooDeep || preview.value.noSaving))
    && !(preview.value?.needsApproval && !form.confirm_below_floor)
);

const openCreate = () => {
    form.reset();
    form.clearErrors();
    editingId.value = null;
    showForm.value = true;
};

const openEdit = (rule) => {
    form.trigger_variant_id = rule.trigger_variant_id;
    form.partner_variant_id = rule.partner_variant_id;
    form.bundle_price = rule.bundle_price;
    form.note = rule.note;
    form.starts_on = rule.starts_on ?? '';
    form.ends_on = rule.ends_on ?? '';
    form.is_active = rule.is_active;
    form.confirm_below_floor = false;
    form.clearErrors();
    editingId.value = rule.id;
    showForm.value = true;
};

const closeForm = () => {
    showForm.value = false;
    editingId.value = null;
    form.reset();
    form.clearErrors();
};

const submit = () => {
    if (!canSubmit.value) return;

    const options = { preserveScroll: true, onSuccess: () => closeForm() };

    if (editingId.value) {
        form.put(`/owner/bundle-rules/${editingId.value}`, options);
    } else {
        form.post('/owner/bundle-rules', options);
    }
};

const actionForm = useForm({});
const toggle = (rule) => actionForm.post(`/owner/bundle-rules/${rule.id}/toggle`, { preserveScroll: true });

const reconfirmTarget = ref(null);

const reconfirmMessage = computed(() => {
    const effective = reconfirmTarget.value?.effective;

    if (!effective) return '';

    if (effective.floor === null) {
        return `Modal ${reconfirmTarget.value.partner_label} belum diisi, jadi untung ruginya tidak bisa dihitung. Barang itu akan dijual ${formatRupiah(effective.written_price)} di dalam paket.`;
    }

    return `${reconfirmTarget.value.partner_label} akan dijual ${formatRupiah(effective.written_price)} di dalam paket, ${formatRupiah(effective.floor - effective.written_price)} di bawah batas untung hari ini (${formatRupiah(effective.floor)}).`;
});

const doReconfirm = () => {
    actionForm.post(`/owner/bundle-rules/${reconfirmTarget.value.id}/reconfirm`, {
        preserveScroll: true,
        onSuccess: () => { reconfirmTarget.value = null; },
    });
};

const deleteTarget = ref(null);

const doDelete = () => {
    actionForm.delete(`/owner/bundle-rules/${deleteTarget.value.id}`, {
        preserveScroll: true,
        onSuccess: () => { deleteTarget.value = null; },
    });
};
</script>

<template>
    <Head title="Paket Hemat" />

    <div class="max-w-5xl mx-auto">
        <div class="flex items-start justify-between mb-6 gap-4">
            <div>
                <h1 class="text-2xl font-bold text-gray-900">Paket Hemat</h1>
                <p v-if="ruleCounts" class="text-sm text-gray-500 mt-1">
                    {{ ruleCounts.live }} berlaku di kasir<template v-if="ruleCounts.dormant"> · {{ ruleCounts.dormant }} tidak berlaku</template>
                </p>
                <p v-else class="text-sm text-gray-500 mt-1">Memuat paket…</p>
                <p class="text-xs text-gray-400 mt-1">
                    Potongannya berlaku otomatis begitu kedua barang ada di keranjang kasir, satu pasang untuk tiap barang pemicu. Belum berlaku di self-order.
                </p>
            </div>
            <button
                type="button"
                class="shrink-0 inline-flex items-center gap-2 px-4 py-2 bg-primary text-primary-foreground text-sm font-medium rounded-lg hover:bg-primary/90 focus:outline-none focus:ring-2 focus:ring-offset-2 focus:ring-ring transition-colors"
                @click="openCreate"
            >
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4" />
                </svg>
                Tambah Paket
            </button>
        </div>

        <!-- Modal Form -->
        <Teleport to="body">
            <Transition
                enter-active-class="transition-opacity duration-200"
                enter-from-class="opacity-0"
                enter-to-class="opacity-100"
                leave-active-class="transition-opacity duration-200"
                leave-from-class="opacity-100"
                leave-to-class="opacity-0"
            >
                <div v-if="showForm" class="fixed inset-0 z-[100] flex items-center justify-center p-4">
                    <div class="absolute inset-0 bg-black/50" @click="closeForm" />
                    <div class="relative bg-white rounded-xl shadow-2xl max-w-lg w-full max-h-[85vh] overflow-y-auto p-6">
                        <h3 class="text-lg font-semibold text-gray-900 mb-4">
                            {{ editingId ? 'Edit Paket' : 'Tambah Paket' }}
                        </h3>

                        <form class="space-y-4" @submit.prevent="submit">
                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Barang pemicu *</label>
                                <SelectDropdown
                                    v-model="form.trigger_variant_id"
                                    :options="variantOptions"
                                    placeholder="Contoh: Nasi Goreng"
                                    searchable
                                    :error="form.errors.trigger_variant_id"
                                />
                                <p class="mt-1 text-xs text-gray-500">Dibayar harga normal.</p>
                            </div>

                            <div>
                                <label class="block text-sm font-medium text-gray-700 mb-1">Barang pasangan *</label>
                                <SelectDropdown
                                    v-model="form.partner_variant_id"
                                    :options="variantOptions"
                                    placeholder="Contoh: Teh Manis"
                                    searchable
                                    :error="form.errors.partner_variant_id"
                                />
                                <p class="mt-1 text-xs text-gray-500">Barang ini yang harganya turun.</p>
                            </div>

                            <div>
                                <label for="bundle-price" class="block text-sm font-medium text-gray-700 mb-1">Harga paket untuk keduanya *</label>
                                <div class="relative">
                                    <span class="absolute left-3 top-1/2 -translate-y-1/2 text-sm text-gray-400">Rp</span>
                                    <input
                                        id="bundle-price"
                                        v-model.number="form.bundle_price"
                                        type="number" min="0" step="500" inputmode="numeric"
                                        class="w-full pl-9 pr-3 py-2 bg-white border border-gray-300 rounded-lg text-sm text-gray-800 focus:outline-none focus:ring-2 focus:ring-ring transition-colors"
                                    />
                                </div>
                                <p v-if="form.errors.bundle_price" class="mt-1 text-xs text-destructive">{{ form.errors.bundle_price }}</p>
                                <p v-else class="mt-1 text-xs text-gray-500">Tambahan seperti topping tetap dibayar penuh di atasnya.</p>
                            </div>

                            <div v-if="preview" class="rounded-lg border border-gray-200 bg-gray-50 px-3 py-2.5 text-xs">
                                <p v-if="preview.tooDeep" class="text-destructive">
                                    Potongannya melebihi harga barang pasangan. Harga paket paling rendah {{ formatRupiah(preview.minimum) }}.
                                </p>
                                <p v-else-if="preview.noSaving" class="text-destructive">
                                    Paket ini tidak menghemat apa pun. Dibeli terpisah, keduanya {{ formatRupiah(preview.separate) }}.
                                </p>
                                <template v-else>
                                    <div class="flex items-center justify-between">
                                        <span class="text-gray-500">Dibeli terpisah</span>
                                        <span class="text-gray-700">{{ formatRupiah(preview.separate) }}</span>
                                    </div>
                                    <div class="flex items-center justify-between mt-1">
                                        <span class="text-gray-500">Barang pasangan di dalam paket</span>
                                        <span class="text-gray-700">
                                            <span class="line-through text-gray-400 mr-1">{{ formatRupiah(preview.partnerPrice) }}</span>
                                            {{ formatRupiah(preview.price) }}
                                        </span>
                                    </div>
                                    <div class="flex items-center justify-between mt-1">
                                        <a
                                            href="/owner/settings/operations"
                                            class="text-gray-500 underline decoration-gray-300 hover:decoration-gray-500"
                                        >Batas untungnya (modal + {{ minMarginPercent }}%)</a>
                                        <span class="text-gray-700">{{ formatRupiah(preview.floor) }}</span>
                                    </div>
                                    <div class="flex items-center justify-between mt-1 font-medium">
                                        <span class="text-gray-700">Dibayar pelanggan</span>
                                        <span class="text-success">{{ formatRupiah(preview.total) }}, hemat {{ formatRupiah(preview.saving) }}</span>
                                    </div>
                                </template>
                            </div>

                            <div
                                v-if="preview?.needsApproval"
                                class="rounded-lg border border-warning/40 bg-warning/10 px-3 py-2.5 text-xs text-warning-foreground"
                            >
                                <p v-if="preview.floor === null">
                                    Modal barang pasangan belum diisi, jadi untung ruginya tidak bisa dihitung.
                                </p>
                                <p v-else>
                                    Barang pasangan terjual {{ formatRupiah(preview.price) }}, {{ formatRupiah(preview.gap) }} di bawah batas untung {{ formatRupiah(preview.floor) }}.
                                </p>
                                <div class="mt-2">
                                    <Checkbox v-model="form.confirm_below_floor" label="Saya setuju menjualnya pada harga ini" />
                                </div>
                            </div>
                            <p v-if="form.errors.confirm_below_floor" class="text-xs text-destructive">{{ form.errors.confirm_below_floor }}</p>

                            <div>
                                <label for="bundle-note" class="block text-sm font-medium text-gray-700 mb-1">Catatan untuk laporan *</label>
                                <input
                                    id="bundle-note"
                                    v-model="form.note"
                                    type="text" maxlength="120"
                                    placeholder="Contoh: Paket makan siang"
                                    class="w-full px-3 py-2 bg-white border border-gray-300 rounded-lg text-sm text-gray-800 placeholder:text-gray-400 focus:outline-none focus:ring-2 focus:ring-ring transition-colors"
                                />
                                <p v-if="form.errors.note" class="mt-1 text-xs text-destructive">{{ form.errors.note }}</p>
                                <p v-else class="mt-1 text-xs text-gray-500">Terbaca kasir di kartu saran, dan ikut tercatat pada tiap penjualan.</p>
                            </div>

                            <div class="grid grid-cols-2 gap-3">
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Mulai</label>
                                    <DatePicker v-model="form.starts_on" block clearable />
                                </div>
                                <div>
                                    <label class="block text-sm font-medium text-gray-700 mb-1">Berakhir</label>
                                    <DatePicker v-model="form.ends_on" block clearable />
                                    <p v-if="form.errors.ends_on" class="mt-1 text-xs text-destructive">{{ form.errors.ends_on }}</p>
                                </div>
                            </div>

                            <Checkbox v-model="form.is_active" label="Aktif" />

                            <div class="flex gap-3 pt-2">
                                <button type="button" class="flex-1 py-2 border border-gray-300 text-gray-700 text-sm font-medium rounded-lg hover:bg-gray-50" @click="closeForm">
                                    Batal
                                </button>
                                <button type="submit" :disabled="!canSubmit" class="flex-1 py-2 bg-primary text-primary-foreground text-sm font-medium rounded-lg hover:bg-primary/90 disabled:opacity-50">
                                    {{ form.processing ? 'Menyimpan…' : 'Simpan' }}
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            </Transition>
        </Teleport>

        <div class="bg-white rounded-lg shadow-sm border border-gray-200 overflow-hidden">
            <Deferred data="rules">
                <template #fallback>
                    <SkeletonTable :rows="5" :columns="4" label="Memuat paket…" />
                </template>

                <div class="overflow-x-auto">
                    <table class="w-full">
                        <thead>
                            <tr class="bg-gray-50 border-b border-gray-200">
                                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Paket</th>
                                <th class="px-5 py-3 text-left text-xs font-semibold text-gray-500 uppercase tracking-wider">Harga</th>
                                <th class="px-5 py-3 text-center text-xs font-semibold text-gray-500 uppercase tracking-wider">Status</th>
                                <th class="px-5 py-3 text-right text-xs font-semibold text-gray-500 uppercase tracking-wider">Aksi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-gray-200">
                            <tr v-for="rule in rules" :key="rule.id" class="hover:bg-gray-50 transition-colors">
                                <td class="px-5 py-4">
                                    <span class="text-sm font-medium text-gray-900 block">{{ rule.trigger_label }}</span>
                                    <span class="text-sm text-gray-700 block">+ {{ rule.partner_label }}</span>
                                    <span class="text-xs text-gray-400">“{{ rule.note }}”</span>
                                    <span v-if="rule.starts_on || rule.ends_on" class="block text-xs text-gray-400">
                                        {{ rule.starts_on ?? 'sekarang' }} s.d. {{ rule.ends_on ?? 'seterusnya' }}
                                    </span>
                                </td>
                                <td class="px-5 py-4 text-sm whitespace-nowrap">
                                    <span v-if="rule.separate_price !== null" class="text-xs text-gray-400 line-through mr-1">{{ formatRupiah(rule.separate_price) }}</span>
                                    <span class="font-medium text-gray-900">{{ formatRupiah(rule.bundle_price) }}</span>
                                    <span v-if="rule.effective?.price != null" class="block text-xs text-gray-500">
                                        Pasangan {{ formatRupiah(rule.effective.price) }}, hemat {{ formatRupiah(rule.effective.discount) }}
                                    </span>
                                    <span v-if="rule.approved_by" class="block text-xs text-gray-400">
                                        Di bawah batas untung, disetujui {{ rule.approved_by }}
                                    </span>
                                </td>
                                <td class="px-5 py-4 text-center">
                                    <span :class="['inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium', STATUS_TONES[statusOf(rule).tone]]">
                                        {{ statusOf(rule).label }}
                                    </span>
                                    <p v-if="rule.effective?.needs_reconfirm" class="mx-auto mt-1.5 max-w-56 text-xs text-warning-foreground">
                                        Keadaannya sudah berubah sejak Anda menyetujui harga ini.
                                        <template v-if="rule.effective.price !== null">
                                            Kasir memakai batas untung {{ formatRupiah(rule.effective.floor) }} untuk barang pasangannya.
                                        </template>
                                        <template v-else>Kasir memakai harga normal.</template>
                                    </p>
                                </td>
                                <td class="px-5 py-4 text-right">
                                    <div class="flex flex-col items-end gap-1.5">
                                        <button
                                            v-if="rule.effective?.needs_reconfirm"
                                            type="button"
                                            class="w-28 px-2.5 py-1.5 text-center text-xs font-medium text-warning-foreground bg-warning/15 border border-warning/30 rounded-lg hover:bg-warning/25 transition-colors"
                                            @click="reconfirmTarget = rule"
                                        >
                                            Setujui ulang
                                        </button>
                                        <button type="button" class="w-28 px-2.5 py-1.5 text-center text-xs font-medium text-gray-700 bg-gray-100 border border-gray-200 rounded-lg hover:bg-gray-200 transition-colors" @click="toggle(rule)">
                                            {{ rule.is_active ? 'Hentikan' : 'Jalankan' }}
                                        </button>
                                        <button type="button" class="w-28 px-2.5 py-1.5 text-center text-xs font-medium text-primary bg-primary/10 border border-primary/20 rounded-lg hover:bg-primary/20 transition-colors" @click="openEdit(rule)">
                                            Edit
                                        </button>
                                        <button type="button" class="w-28 px-2.5 py-1.5 text-center text-xs font-medium text-destructive bg-destructive/10 border border-destructive/20 rounded-lg hover:bg-destructive/20 transition-colors" @click="deleteTarget = rule">
                                            Hapus
                                        </button>
                                    </div>
                                </td>
                            </tr>
                            <tr v-if="rules && rules.length === 0">
                                <td colspan="4" class="px-5 py-12 text-center">
                                    <p class="text-sm text-gray-500">Belum ada paket</p>
                                    <p class="mt-1 text-xs text-gray-400">Contoh: Nasi Goreng dan Teh Manis, berdua Rp 25.000.</p>
                                    <button type="button" class="mt-3 text-sm text-primary hover:text-primary/80 font-medium" @click="openCreate">
                                        Tambah paket pertama
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </Deferred>
        </div>
    </div>

    <ConfirmDialog
        :show="!!reconfirmTarget"
        title="Setujui harga paket ini lagi?"
        :message="reconfirmMessage"
        confirm-text="Setujui"
        @confirm="doReconfirm"
        @cancel="reconfirmTarget = null"
    />

    <ConfirmDialog
        :show="!!deleteTarget"
        title="Hapus paket ini?"
        message="Penjualan yang sudah memakainya tidak berubah. Kalau hanya ingin menghentikan sementara, pakai Hentikan."
        confirm-text="Hapus"
        variant="danger"
        @confirm="doDelete"
        @cancel="deleteTarget = null"
    />
</template>
