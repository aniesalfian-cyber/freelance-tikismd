@extends('layouts.app', ['title' => 'Laporan Wajib Akhir Hari', 'subtitle' => 'Rekonsiliasi seluruh pekerjaan Pickup & Delivery hari ini'])

@section('content')
@php
    $initialItems = [];
    foreach ($tasks as $t) {
        $initialItems[$t->id] = [
            'task_id' => $t->id,
            'is_pickup' => $t->isPickupTask(),
            'resolution_status' => old("items.{$t->id}.resolution_status", $t->resolution_status ?? ''),
            'failure_reason' => old("items.{$t->id}.failure_reason", $t->failure_reason ?? ''),
            'transferred_to_user_id' => (string) old("items.{$t->id}.transferred_to_user_id", $t->transferred_to_user_id ?? ''),
            'transfer_notes' => old("items.{$t->id}.transfer_notes", $t->transfer_notes ?? ''),
            'notes' => old("items.{$t->id}.notes", $t->notes ?? ''),
        ];
    }
@endphp

<div class="max-w-xl mx-auto space-y-4 pb-8"
     x-data="{
         items: @js($initialItems),
         courierNotes: @js(old('courier_notes', $existingReport?->courier_notes ?? '')),
         submitting: false,
         lat: null,
         lng: null,
         initCoords() {
             const c = window.__hsmLatestCoords;
             if (c) {
                 this.lat = c.lat;
                 this.lng = c.lng;
             }
         },
         totalCount() {
             return Object.keys(this.items).length;
         },
         selectedCount() {
             return Object.values(this.items).filter(i => i.resolution_status !== '').length;
         },
         setAllBerhasil() {
             Object.keys(this.items).forEach(k => {
                 if (!this.items[k].resolution_status) {
                     this.items[k].resolution_status = 'berhasil';
                 }
             });
         },
         validationMessage() {
             const list = Object.values(this.items);
             const missing = list.filter(i => !i.resolution_status).length;
             if (missing > 0) {
                 return `${missing} pekerjaan belum dipilih status akhirnya.`;
             }
             for (const item of list) {
                 if (item.resolution_status === 'gagal' && (!item.failure_reason || item.failure_reason.trim().length < 5)) {
                     return 'Alasan kegagalan wajib diisi (minimal 5 karakter) pada tugas yang berstatus Gagal.';
                 }
                 if (item.resolution_status === 'transfer' && !item.transferred_to_user_id) {
                     return 'Pilih kurir tujuan pada tugas yang berstatus Transfer Tugas.';
                 }
             }
             return '';
         },
         canSubmit() {
             return this.totalCount() > 0 && this.validationMessage() === '' && !this.submitting;
         }
     }"
     x-init="initCoords()">

    <!-- Header & Batas Waktu Lapor -->
    <div class="glass p-4 space-y-2.5">
        <div class="flex items-center justify-between gap-2 flex-wrap">
            <span class="badge badge-orange text-[10px]">Batas Lapor {{ $deadlineTime }} WITA</span>
            @if($existingReport)
                <span class="badge badge-success text-[10px]">Tersimpan {{ $existingReport->submitted_at?->format('H:i') }} WITA</span>
            @endif
        </div>
        <h2 class="text-base font-extrabold text-slate-900">Checklist Pekerjaan Hari Ini ({{ $tasks->count() }})</h2>
        <p class="text-xs text-slate-600 leading-relaxed">
            Tetapkan status akhir untuk setiap pekerjaan di bawah ini. Laporan hanya dapat dikirim setelah <b>seluruh item dipilih</b>.
        </p>

        @if($tasks->isNotEmpty())
            <div class="pt-2 border-t border-slate-200/80 flex items-center justify-between gap-2 flex-wrap">
                <div class="text-xs font-bold text-slate-800">
                    Progres Pengisian: <span class="text-orange-600 font-extrabold" x-text="selectedCount() + ' / ' + totalCount()"></span>
                </div>
                <button type="button" @click="setAllBerhasil()"
                        class="btn btn-ghost btn-sm min-h-11 text-xs font-bold">
                    Isi Sisa Tugas = Berhasil
                </button>
            </div>
        @endif
    </div>

    @if($tasks->isEmpty())
        <div class="glass p-8 text-center space-y-3">
            <div class="text-sm font-extrabold text-slate-900">Tidak Ada Penugasan Hari Ini</div>
            <p class="text-xs text-slate-600">Anda belum memiliki daftar pekerjaan pada hari ini sehingga tidak ada checklist akhir hari yang perlu dikirim.</p>
            <a href="{{ route('pwa.workspace') }}" class="btn btn-primary min-h-11 px-5 inline-flex">Kembali ke Beranda</a>
        </div>
    @else
        <form method="POST" action="{{ route('pwa.eod.submit') }}" class="space-y-4"
              @submit="initCoords(); if (!canSubmit()) { $event.preventDefault(); return; } submitting = true">
            @csrf
            <input type="hidden" name="latitude" :value="lat ?? ''">
            <input type="hidden" name="longitude" :value="lng ?? ''">

            @foreach($tasks as $idx => $t)
                @php
                    $tid = $t->id;
                    $isPickup = $t->isPickupTask();
                    $hasAutoVisit = $t->auto_checkin_at !== null || in_array($t->outlet_id, $visitedOutletIds, true);
                @endphp
                <section class="glass p-4 space-y-3 border border-slate-200/90">
                    <input type="hidden" name="items[{{ $tid }}][task_id]" value="{{ $tid }}">
                    <input type="hidden" name="items[{{ $tid }}][resolution_status]" :value="items[{{ $tid }}].resolution_status">

                    <!-- Info Tugas & Bukti Geofence Otomatis -->
                    <div class="space-y-1.5">
                        <div class="flex items-center justify-between gap-2 flex-wrap">
                            <span class="font-mono text-[11px] font-extrabold text-orange-700">{{ $idx + 1 }}. {{ $t->task_number }}</span>
                            @if($hasAutoVisit)
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-50 text-emerald-800 border border-emerald-300">
                                    <x-icon name="check" class="w-3 h-3" />
                                    Auto Check-In {{ $t->auto_checkin_at ? $t->auto_checkin_at->format('H:i') : 'Tercatat' }}
                                    @if($t->auto_dwell_seconds)
                                        ({{ max(1, (int) ceil($t->auto_dwell_seconds / 60)) }}m)
                                    @endif
                                </span>
                            @else
                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[10px] font-semibold bg-slate-100 text-slate-700 border border-slate-300">
                                    Belum ada log Auto Check-In
                                </span>
                            @endif
                        </div>

                        <h3 class="text-sm font-extrabold text-slate-900 leading-snug">{{ $t->title }}</h3>
                        <div class="text-xs text-slate-600 flex items-center justify-between gap-2 flex-wrap">
                            <span class="font-semibold text-slate-800">{{ $t->outlet?->name }} ({{ $t->outlet?->typeLabel() }})</span>
                            <span class="font-mono text-[11px]">Jadwal {{ $t->startTimeShort() }}</span>
                        </div>
                    </div>

                    <!-- 4 Tombol Pilihan Status Akhir (Thumb-Friendly >= 44px) -->
                    <div class="grid grid-cols-2 gap-2 pt-1" role="radiogroup" aria-label="Status akhir tugas {{ $t->task_number }}">
                        <button type="button"
                                @click="items[{{ $tid }}].resolution_status = 'berhasil'"
                                :aria-checked="items[{{ $tid }}].resolution_status === 'berhasil'"
                                role="radio"
                                class="min-h-11 px-3 py-2 rounded-xl border text-xs font-extrabold flex items-center justify-center gap-1.5 transition cursor-pointer"
                                :class="items[{{ $tid }}].resolution_status === 'berhasil'
                                    ? 'bg-emerald-600 text-white border-emerald-700 shadow-sm'
                                    : 'bg-white text-slate-800 border-slate-300 hover:bg-slate-50'">
                            <x-icon name="check" class="w-3.5 h-3.5 flex-none" />
                            <span>Berhasil</span>
                        </button>

                        <button type="button"
                                @click="items[{{ $tid }}].resolution_status = 'gagal'"
                                :aria-checked="items[{{ $tid }}].resolution_status === 'gagal'"
                                role="radio"
                                class="min-h-11 px-3 py-2 rounded-xl border text-xs font-extrabold flex items-center justify-center gap-1.5 transition cursor-pointer"
                                :class="items[{{ $tid }}].resolution_status === 'gagal'
                                    ? 'bg-red-600 text-white border-red-700 shadow-sm'
                                    : 'bg-white text-slate-800 border-slate-300 hover:bg-slate-50'">
                            <x-icon name="x" class="w-3.5 h-3.5 flex-none" />
                            <span>Gagal</span>
                        </button>

                        <button type="button"
                                @click="items[{{ $tid }}].resolution_status = 'transfer'"
                                :aria-checked="items[{{ $tid }}].resolution_status === 'transfer'"
                                role="radio"
                                class="min-h-11 px-3 py-2 rounded-xl border text-xs font-extrabold flex items-center justify-center gap-1.5 transition cursor-pointer"
                                :class="items[{{ $tid }}].resolution_status === 'transfer'
                                    ? 'bg-amber-600 text-white border-amber-700 shadow-sm'
                                    : 'bg-white text-slate-800 border-slate-300 hover:bg-slate-50'">
                            <x-icon name="repeat" class="w-3.5 h-3.5 flex-none" />
                            <span>Transfer Tugas</span>
                        </button>

                        @if($isPickup)
                            <button type="button"
                                    @click="items[{{ $tid }}].resolution_status = 'pickup_kosong'"
                                    :aria-checked="items[{{ $tid }}].resolution_status === 'pickup_kosong'"
                                    role="radio"
                                    class="min-h-11 px-3 py-2 rounded-xl border text-xs font-extrabold flex items-center justify-center gap-1.5 transition cursor-pointer"
                                    :class="items[{{ $tid }}].resolution_status === 'pickup_kosong'
                                        ? 'bg-sky-700 text-white border-sky-800 shadow-sm'
                                        : 'bg-white text-slate-800 border-slate-300 hover:bg-slate-50'">
                                <x-icon name="clipboard" class="w-3.5 h-3.5 flex-none" />
                                <span>Pickup Kosong</span>
                            </button>
                        @else
                            <div class="min-h-11 px-3 py-2 rounded-xl border border-dashed border-slate-300 bg-slate-50 text-[11px] text-slate-500 flex items-center justify-center text-center">
                                Khusus Tugas Pickup
                            </div>
                        @endif
                    </div>

                    <!-- Form Tambahan Kondisional Sesuai Pilihan -->
                    <div x-show="items[{{ $tid }}].resolution_status === 'gagal'" x-cloak class="space-y-1.5 pt-1">
                        <label for="fail-{{ $tid }}" class="label text-red-800 font-extrabold">Alasan Kegagalan Wajib Diisi (*)</label>
                        <textarea id="fail-{{ $tid }}"
                                  name="items[{{ $tid }}][failure_reason]"
                                  x-model="items[{{ $tid }}].failure_reason"
                                  :required="items[{{ $tid }}].resolution_status === 'gagal'"
                                  rows="2"
                                  placeholder="Contoh: Penerima pindah alamat / toko sudah tutup saat tiba..."
                                  class="input text-xs border-red-300 focus:border-red-500"></textarea>
                    </div>

                    <div x-show="items[{{ $tid }}].resolution_status === 'transfer'" x-cloak class="space-y-2.5 pt-1">
                        <div>
                            <label for="trf-user-{{ $tid }}" class="label font-extrabold">Alihkan ke Kurir Tujuan (*)</label>
                            <select id="trf-user-{{ $tid }}"
                                    name="items[{{ $tid }}][transferred_to_user_id]"
                                    x-model="items[{{ $tid }}].transferred_to_user_id"
                                    :required="items[{{ $tid }}].resolution_status === 'transfer'"
                                    class="input min-h-11 text-xs">
                                <option value="">-- Pilih Kurir Penerima Tugas --</option>
                                @foreach($fellowCouriers as $fc)
                                    <option value="{{ $fc->id }}">{{ $fc->name }} ({{ $fc->specialization }})</option>
                                @endforeach
                            </select>
                        </div>
                        <div>
                            <label for="trf-note-{{ $tid }}" class="label">Catatan Pengalihan (Opsional)</label>
                            <input id="trf-note-{{ $tid }}"
                                   type="text"
                                   name="items[{{ $tid }}][transfer_notes]"
                                   x-model="items[{{ $tid }}].transfer_notes"
                                   placeholder="Contoh: Kendala armada, dialihkan ke kurir rute terdekat"
                                   class="input min-h-11 text-xs">
                        </div>
                    </div>

                    <div x-show="items[{{ $tid }}].resolution_status === 'berhasil' || items[{{ $tid }}].resolution_status === 'pickup_kosong'" x-cloak class="pt-1">
                        <label for="note-{{ $tid }}" class="label">Catatan Tambahan (Opsional)</label>
                        <input id="note-{{ $tid }}"
                               type="text"
                               name="items[{{ $tid }}][notes]"
                               x-model="items[{{ $tid }}].notes"
                               :placeholder="items[{{ $tid }}].resolution_status === 'pickup_kosong' ? 'Contoh: Konfirmasi kasir gerai nihil kiriman hari ini' : 'Catatan serah terima bila diperlukan...'"
                               class="input min-h-11 text-xs">
                    </div>
                </section>
            @endforeach

            <!-- Catatan Penutup Shift & Tombol Submit di Area Jempol -->
            <div class="glass p-4 space-y-3 border border-slate-300">
                <div>
                    <label for="courier-notes" class="label">Catatan Penutup Shift Harian (Opsional)</label>
                    <textarea id="courier-notes" name="courier_notes" x-model="courierNotes" rows="2"
                              placeholder="Catatan kondisi rute atau kendala umum hari ini..."
                              class="input text-xs"></textarea>
                </div>

                <template x-if="validationMessage() !== ''">
                    <div class="p-3 rounded-xl bg-amber-50 border border-amber-300 text-amber-950 text-xs font-semibold flex items-center gap-2">
                        <x-icon name="alert" class="w-4 h-4 text-amber-800 flex-none" />
                        <span x-text="validationMessage()"></span>
                    </div>
                </template>

                <button type="submit"
                        :disabled="!canSubmit()"
                        class="btn btn-primary min-h-12 w-full text-sm font-extrabold shadow-md disabled:opacity-55 disabled:cursor-not-allowed">
                    <x-icon name="check" class="w-4 h-4" />
                    <span x-text="submitting ? 'Menyimpan Laporan Akhir Hari...' : 'Finalisasi & Kirim Laporan Akhir Hari'">
                        Finalisasi & Kirim Laporan Akhir Hari
                    </span>
                </button>
            </div>
        </form>
    @endif
</div>
@endsection
