@extends('layouts.app')

@section('content')
<div class="space-y-6">

    <!-- Top Navigation Header -->
    <div class="flex items-center justify-between gap-3">
        <div class="flex items-center gap-2.5">
            <a href="{{ route('master.index') }}" class="w-9 h-9 rounded-xl bg-white border border-slate-200 text-slate-700 hover:text-maroon-800 hover:border-maroon-300 flex items-center justify-center shadow-sm transition-all active:scale-95">
                <i data-lucide="arrow-left" class="w-5 h-5"></i>
            </a>
            <div>
                <h1 class="text-lg sm:text-xl font-extrabold text-slate-800 tracking-tight">Sinkronisasi Data</h1>
                <p class="text-xs text-slate-400">Sinkronisasi stok sistem dengan gudang</p>
            </div>
        </div>
    </div>

    <!-- Form Koreksi Stok Gudang (Engine) -->
    <div class="farm-card p-5 sm:p-6">
        <div class="flex items-center gap-3 pb-4 border-b border-slate-100 mb-5">
            <div class="w-10 h-10 rounded-xl bg-maroon-50 text-maroon-800 flex items-center justify-center font-bold text-lg">
                ⚙
            </div>
            <div>
                <h2 class="text-sm sm:text-base font-bold text-slate-800">Koreksi Stok Gudang</h2>
                <p class="text-xs text-slate-400">Penyesuaian untuk menyinkronkan stok sistem dengan gudang</p>
            </div>
        </div>

        <form method="POST" action="{{ route('master.settings.update') }}" class="space-y-4">
            @csrf

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <!-- 7. Koreksi Stok Telur Gudang -->
                <div class="p-3.5 rounded-xl border border-slate-200/80 bg-slate-50/50 space-y-1.5 sm:col-span-2">
                    <div>
                        <label class="block text-xs font-bold text-slate-700">Koreksi Stok Telur Gudang</label>
                        <span class="text-[11px] text-slate-400">Penyesuaian sinkron gudang dalam kg, 10 kg otomatis jadi 1 peti (boleh negatif)</span>
                    </div>
                    <div class="relative flex items-center bg-white rounded-xl border border-slate-200 overflow-hidden shadow-xs focus-within:ring-2 focus-within:ring-maroon-800/20 focus-within:border-maroon-800">
                        <input type="number" step="0.1" name="koreksi_stok_telur_kg" value="{{ $systemSettings['koreksi_stok_telur_kg'] ?? '12' }}" required class="w-full px-3 py-2 text-xs sm:text-sm font-bold text-slate-800 border-none outline-none text-right">
                        <span class="px-3 py-2 text-xs font-bold text-slate-500 bg-slate-100 border-l border-slate-200">kg</span>
                    </div>
                </div>
                <!-- Koreksi Stok Pakan Gudang -->
                <div class="p-3.5 rounded-xl border border-slate-200/80 bg-slate-50/50 space-y-3 sm:col-span-2">
                    <div>
                        <label class="block text-xs font-bold text-slate-700">Koreksi Stok Pakan Gudang (per Jenis Pakan)</label>
                        <span class="text-[11px] text-slate-400">Penyesuaian sinkron gudang dalam kg untuk tiap jenis pakan (boleh negatif). Jenis pakan baru yang ditambahkan akan muncul di sini otomatis.</span>
                    </div>
                    @forelse($feedCorrections as $fc)
                        <div class="space-y-1">
                            <span class="block text-[11px] font-bold text-slate-600">🌾 {{ $fc['name'] }}@if(!empty($fc['legacy_included'])) <span class="font-medium text-amber-600">(sudah termasuk koreksi lama)</span>@endif</span>
                            <div class="relative flex items-center bg-white rounded-xl border border-slate-200 overflow-hidden shadow-xs focus-within:ring-2 focus-within:ring-maroon-800/20 focus-within:border-maroon-800">
                                <input type="number" step="0.1" name="koreksi_pakan[{{ $fc['id'] }}]" value="{{ rtrim(rtrim(number_format($fc['kg'], 1, '.', ''), '0'), '.') ?: '0' }}" required class="w-full px-3 py-2 text-xs sm:text-sm font-bold text-slate-800 border-none outline-none text-right">
                                <span class="px-3 py-2 text-xs font-bold text-slate-500 bg-slate-100 border-l border-slate-200">kg</span>
                            </div>
                        </div>
                    @empty
                        <p class="text-[11px] text-slate-400 italic">Belum ada jenis pakan aktif. Tambahkan jenis pakan di aplikasi perjalanan (Data Master).</p>
                    @endforelse
                </div>
            </div>

            <div class="pt-4 border-t border-slate-100 flex justify-end gap-3">
                <a href="{{ route('master.index') }}" class="px-4 py-2.5 rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-bold transition-all active:scale-95 flex items-center gap-1.5">
                    Kembali
                </a>
                <button type="submit" class="px-5 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white text-xs font-bold shadow-md transition-all active:scale-95 flex items-center gap-2">
                    <i data-lucide="save" class="w-4 h-4"></i>
                    <span>Simpan Koreksi</span>
                </button>
            </div>
        </form>
    </div>

    <!-- Informasi Lingkungan & Status Aplikasi -->
    <div class="farm-card p-5 sm:p-6 space-y-5">
        <div class="space-y-4">
            <div class="flex items-center justify-between py-3 border-b border-slate-100">
                <div>
                    <h3 class="text-sm font-bold text-slate-800">Tema Warna Antarmuka</h3>
                    <p class="text-xs text-slate-400">Tema default yang diterapkan pada seluruh modul</p>
                </div>
                <div class="flex items-center gap-2">
                    <span class="w-4 h-4 rounded-full bg-maroon-800 border-2 border-white shadow-xs"></span>
                    <span class="text-xs font-bold text-maroon-800">Merah Marun & Putih</span>
                </div>
            </div>

            <div class="flex items-center justify-between py-3 border-b border-slate-100">
                <div>
                    <h3 class="text-sm font-bold text-slate-800">Versi Aplikasi</h3>
                    <p class="text-xs text-slate-400">Nochi Farm Input System</p>
                </div>
                <span class="px-2.5 py-1 rounded-lg text-xs font-extrabold bg-slate-100 text-slate-700">
                    v1.0.0 Stable
                </span>
            </div>

            <div class="flex items-center justify-between py-3 border-b border-slate-100">
                <div>
                    <h3 class="text-sm font-bold text-slate-800">Koneksi Database Bersama</h3>
                    <p class="text-xs text-slate-400">Terintegrasi dengan sistem penjualan & gudang Nochi Farm</p>
                </div>
                <div class="flex items-center gap-2">
                    <span class="w-2 h-2 rounded-full bg-emerald-500 animate-pulse"></span>
                    <span class="text-xs font-bold text-emerald-700">Terhubung (MySQL nochifram)</span>
                </div>
            </div>
        </div>

        <div class="pt-2 flex justify-start">
            <a href="{{ route('master.info-farm') }}" class="px-5 py-2.5 rounded-xl bg-maroon-800 hover:bg-maroon-900 text-white text-xs font-bold shadow-md transition-all active:scale-95">
                Buka Pengaturan Info Farm & Tampilan
            </a>
        </div>
    </div>

</div>
@endsection
