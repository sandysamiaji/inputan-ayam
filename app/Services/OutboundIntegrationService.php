<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use App\Models\EggProduction;
use App\Models\FeedConsumption;
use App\Models\FarmStock;
use Carbon\Carbon;

class OutboundIntegrationService
{
    /**
     * Ringkasan Barang Keluar Telur (Penjualan nochifram + Mutasi Gudang)
     */
    public static function getEggOutboundSummary($startDate = null, $endDate = null)
    {
        $kgPerPeti = \App\Models\Setting::getBeratPeti(); // 1 peti = Parameter Umum (Master Data)
        $queryPeti = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sales.category', 'telur')
            ->where('sale_items.unit', 'Peti');

        $queryKg = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sales.category', 'telur')
            ->where('sale_items.unit', 'Kg');

        $queryRevenue = DB::table('sales')
            ->where('category', 'telur');

        if ($startDate && $endDate) {
            $queryPeti->whereBetween('sales.date', [$startDate, $endDate]);
            $queryKg->whereBetween('sales.date', [$startDate, $endDate]);
            $queryRevenue->whereBetween('sales.date', [$startDate, $endDate]);
        }

        $petiSold = (float) $queryPeti->sum('sale_items.quantity');
        $kgSold = (float) $queryKg->sum('sale_items.quantity');
        $totalRevenue = (float) $queryRevenue->sum('sales.total_amount');
        $transactionCount = (int) $queryRevenue->count();

        // === Stok keluar akibat PERJALANAN ===
        // Telur yang dibawa perjalanan langsung mengurangi stok gudang (tanpa menunggu laku).
        // Telur yang dikembalikan (peti_returned/kiloan_returned) dihitung masuk lagi ke gudang.
        // Penjualan yang terhubung ke perjalanan seperti itu TIDAK dihitung lagi agar tidak ganda.
        $tripOutPeti = 0.0;
        $tripOutKg = 0.0;
        $stockSoldPeti = $petiSold;
        $stockSoldKg = $kgSold;
        if (\Illuminate\Support\Facades\Schema::hasTable('trips')
            && \Illuminate\Support\Facades\Schema::hasColumn('trips', 'initial_peti')
            && \Illuminate\Support\Facades\Schema::hasColumn('sales', 'trip_id')) {
            // Hanya perjalanan AKTIF atau yang diselesaikan dengan form baru (punya finished_at, jumlah
            // dikembalikan wajib & tervalidasi). Perjalanan lama (finished_at kosong) dihitung via penjualan
            // seperti semula, karena kolom dikembalikan-nya 0 dan tidak bisa dipercaya.
            $hasFinishedAt = \Illuminate\Support\Facades\Schema::hasColumn('trips', 'finished_at');
            $tripScope = function ($q) use ($hasFinishedAt) {
                $q->where(function ($w) {
                    $w->where('initial_peti', '>', 0)->orWhere('initial_kg', '>', 0);
                })->where(function ($w) use ($hasFinishedAt) {
                    $w->where('status', 'active');
                    if ($hasFinishedAt) {
                        $w->orWhereNotNull('finished_at');
                    }
                });
            };
            $tripQ = DB::table('trips')->where($tripScope);
            if ($startDate && $endDate) {
                $tripQ->whereBetween('date', [$startDate, $endDate]);
            }
            $tripOutPeti = (float) (clone $tripQ)->selectRaw('COALESCE(SUM(initial_peti - COALESCE(peti_returned, 0)), 0) as v')->value('v');
            $tripOutKg = (float) (clone $tripQ)->selectRaw('COALESCE(SUM(initial_kg - COALESCE(kiloan_returned, 0)), 0) as v')->value('v');

            // Penjualan di luar perjalanan yang sudah dihitung via trips (stand, pusat, trip lama tanpa data bawaan)
            $notInTrip = function ($q) use ($tripScope) {
                $q->whereNull('sales.trip_id')->orWhereNotIn('sales.trip_id', function ($sub) use ($tripScope) {
                    $sub->select('id')->from('trips')->where($tripScope);
                });
            };
            $sp = DB::table('sale_items')->join('sales', 'sale_items.sale_id', '=', 'sales.id')
                ->where('sales.category', 'telur')->where('sale_items.unit', 'Peti')->where($notInTrip);
            $sk = DB::table('sale_items')->join('sales', 'sale_items.sale_id', '=', 'sales.id')
                ->where('sales.category', 'telur')->where('sale_items.unit', 'Kg')->where($notInTrip);
            if ($startDate && $endDate) {
                $sp->whereBetween('sales.date', [$startDate, $endDate]);
                $sk->whereBetween('sales.date', [$startDate, $endDate]);
            }
            $stockSoldPeti = (float) $sp->sum('sale_items.quantity');
            $stockSoldKg = (float) $sk->sum('sale_items.quantity');
        }

        // Mutasi keluar manual farm_stocks jika ada (Peti & Kg terpisah)
        $manualKeluarPetiQuery = FarmStock::where('category', 'telur')->where('type', 'keluar')->where(function ($q) {
            $q->where('unit', 'Peti')->orWhere('unit', 'peti');
        });
        $manualKeluarKgQuery = FarmStock::where('category', 'telur')->where('type', 'keluar')->where(function ($q) {
            $q->where('unit', 'Kg')->orWhere('unit', 'kg');
        });
        if ($startDate && $endDate) {
            $manualKeluarPetiQuery->whereBetween('date', [$startDate, $endDate]);
            $manualKeluarKgQuery->whereBetween('date', [$startDate, $endDate]);
        }
        $manualKeluarPeti = (float) $manualKeluarPetiQuery->sum('quantity');
        $manualKeluarKg = (float) $manualKeluarKgQuery->sum('quantity');

        // Total produksi telur kandang (Barang Masuk & Telur Rusak)
        $prodQuery = EggProduction::with(['coop.flock', 'flock']);
        if ($startDate && $endDate) {
            $prodQuery->whereBetween('date', [$startDate, $endDate]);
        }
        $eggProductions = $prodQuery->get();

        $totalProducedCrates = (float) $eggProductions->sum('crates_count');
        $totalProducedEggs = (int) $eggProductions->sum('total_eggs');
        $totalProducedWeightKg = (float) $eggProductions->sum('weight_kg');

        $totalBrokenEggs = 0;
        $totalBrokenKgFromEggs = 0.0;
        // Telur pecah hanya mengurangi stok sampai tanggal ini (angka lama); setelahnya hanya info.
        $deductBrokenKg = 0.0;
        $brokenCutoff = "2026-11-27";

        foreach ($eggProductions as $ep) {
            $bEggs = (int) $ep->broken_eggs;
            if ($bEggs > 0) {
                $totalBrokenEggs += $bEggs;
                // Ambil Target Berat Telur dari data master Standar Produksi (https://input.nochifarm.com/master/standar-produksi)
                // berdasarkan umur minggu ayam pada tanggal produksi tersebut
                $targetWeightKg = \App\Services\ProductionStandardService::getTargetEggWeightKgForCoop($ep->coop, $ep->date);
                $totalBrokenKgFromEggs += ($bEggs * $targetWeightKg);
                if (\Carbon\Carbon::parse($ep->date)->toDateString() <= $brokenCutoff) $deductBrokenKg += ($bEggs * $targetWeightKg);
            }
        }

        // Mutasi manual FarmStock telur (Butir rusak) jika ada
        $manualKeluarButirQuery = FarmStock::where('category', 'telur')->where('type', 'keluar')->where(function ($q) {
            $q->where('unit', 'Butir')->orWhere('unit', 'butir')->orWhere('unit', 'Btr');
        });
        if ($startDate && $endDate) {
            $manualKeluarButirQuery->whereBetween('date', [$startDate, $endDate]);
        }
        $manualKeluarButirList = $manualKeluarButirQuery->get();
        foreach ($manualKeluarButirList as $fsb) {
            $qty = (int) $fsb->quantity;
            if ($qty > 0) {
                $totalBrokenEggs += $qty;
                $targetWeightKg = \App\Services\ProductionStandardService::getTargetEggWeightKgForCoop(null, $fsb->date);
                $totalBrokenKgFromEggs += ($qty * $targetWeightKg);
                if (\Carbon\Carbon::parse($fsb->date)->toDateString() <= $brokenCutoff) $deductBrokenKg += ($qty * $targetWeightKg);
            }
        }

        $brokenEggsToKg = round($totalBrokenKgFromEggs, 1);

        // Mutasi masuk manual farm_stocks jika ada (Peti & Kg terpisah)
        $farmStockMasukPetiQuery = FarmStock::where('category', 'telur')->where('type', 'masuk')->where(function ($q) {
            $q->where('unit', 'Peti')->orWhere('unit', 'peti');
        });
        $farmStockMasukKgQuery = FarmStock::where('category', 'telur')->where('type', 'masuk')->where(function ($q) {
            $q->where('unit', 'Kg')->orWhere('unit', 'kg');
        });
        if ($startDate && $endDate) {
            $farmStockMasukPetiQuery->whereBetween('date', [$startDate, $endDate]);
            $farmStockMasukKgQuery->whereBetween('date', [$startDate, $endDate]);
        }
        $farmStockMasukPeti = (float) $farmStockMasukPetiQuery->sum('quantity');
        $farmStockMasukKg = (float) $farmStockMasukKgQuery->sum('quantity');

        // Normalisasi Penjualan (10 kg = 1 Peti, Peti bilangan bulat)
        if ($kgSold >= $kgPerPeti) {
            $extraSoldPeti = (int) floor($kgSold / $kgPerPeti);
            $petiSold = (int) round($petiSold + $extraSoldPeti);
            $kgSold = round($kgSold - ($extraSoldPeti * $kgPerPeti), 1);
        } else {
            $petiSold = (int) round($petiSold);
            $kgSold = round($kgSold, 1);
        }

        // Normalisasi Telur Rusak (10 kg = 1 Peti, Peti selalu bilangan bulat tanpa koma)
        $rawBrokenPeti = (float) $manualKeluarPeti;
        $rawBrokenKg = (float) ($manualKeluarKg + $brokenEggsToKg);
        if ($rawBrokenKg >= $kgPerPeti) {
            $extraBrokenPeti = (int) floor($rawBrokenKg / $kgPerPeti);
            $totalBrokenPeti = (int) round($rawBrokenPeti + $extraBrokenPeti);
            $totalBrokenKg = round($rawBrokenKg - ($extraBrokenPeti * $kgPerPeti), 1);
        } else {
            $totalBrokenPeti = (int) round($rawBrokenPeti);
            $totalBrokenKg = round($rawBrokenKg, 1);
        }

        // Total telur masuk bersih (10 kg = 1 Peti, Peti bilangan bulat)
        $rawMasukPeti = (float) ($totalProducedCrates + $farmStockMasukPeti);
        $rawMasukKg = (float) ($totalProducedWeightKg + $farmStockMasukKg);
        // Koreksi sinkron gudang (Master > Pengaturan), hanya untuk stok keseluruhan (bukan per periode)
        if (!($startDate && $endDate)) $rawMasukKg += \App\Models\Setting::getFloat('koreksi_stok_telur_kg', 12.0);
        if ($rawMasukKg >= $kgPerPeti) {
            $extraMasukPeti = (int) floor($rawMasukKg / $kgPerPeti);
            $totalMasukPeti = (int) round($rawMasukPeti + $extraMasukPeti);
            $totalMasukKg = round($rawMasukKg - ($extraMasukPeti * $kgPerPeti), 1);
        } else {
            $totalMasukPeti = (int) round($rawMasukPeti);
            $totalMasukKg = round($rawMasukKg, 1);
        }

        // Total telur keluar bersih (10 kg = 1 Peti, Peti bilangan bulat)
        // Menggabungkan Penjualan + Telur Rusak
        $rawKeluarPeti = (float) ($stockSoldPeti + $tripOutPeti + $manualKeluarPeti);
        $rawKeluarKg = (float) ($stockSoldKg + $tripOutKg + $manualKeluarKg + round($deductBrokenKg, 1));
        if ($rawKeluarKg >= $kgPerPeti) {
            $extraKeluarPeti = (int) floor($rawKeluarKg / $kgPerPeti);
            $totalKeluarPeti = (int) round($rawKeluarPeti + $extraKeluarPeti);
            $totalKeluarKg = round($rawKeluarKg - ($extraKeluarPeti * $kgPerPeti), 1);
        } else {
            $totalKeluarPeti = (int) round($rawKeluarPeti);
            $totalKeluarKg = round($rawKeluarKg, 1);
        }
        $totalKeluarEggs = $totalBrokenEggs;

        // Stok saat ini (Peti selalu integer, konversi 10 kg = 1 Peti)
        $netTotalKg = round((($totalMasukPeti * $kgPerPeti) + $totalMasukKg) - (($totalKeluarPeti * $kgPerPeti) + $totalKeluarKg), 1);
        if ($netTotalKg >= 0) {
            $currentStockPeti = (int) floor($netTotalKg / $kgPerPeti);
            $currentStockKgTotal = round($netTotalKg - ($currentStockPeti * $kgPerPeti), 1);
        } else {
            $absNetKg = abs($netTotalKg);
            $currentStockPeti = - (int) floor($absNetKg / $kgPerPeti);
            $currentStockKgTotal = - round($absNetKg - (abs($currentStockPeti) * $kgPerPeti), 1);
        }
        $currentStockEggs = 0;

        return [
            'peti_sold' => $petiSold,
            'kg_sold' => $kgSold,
            'total_revenue' => $totalRevenue,
            'transaction_count' => $transactionCount,
            'manual_keluar_peti' => $manualKeluarPeti,
            'manual_keluar_kg' => $manualKeluarKg,
            'total_keluar_peti' => $totalKeluarPeti,
            'total_keluar_kg' => $totalKeluarKg,
            'total_keluar_eggs' => $totalKeluarEggs,
            'total_produced_crates' => $totalMasukPeti,
            'total_produced_eggs' => $totalProducedEggs,
            'total_produced_kg' => $totalMasukKg,
            'total_broken_eggs' => $totalBrokenEggs,
            'total_broken_peti' => $totalBrokenPeti,
            'total_broken_kg' => $totalBrokenKg,
            'current_stock_peti' => $currentStockPeti,
            'current_stock_kg_total' => $currentStockKgTotal,
            'current_stock_eggs' => $currentStockEggs,
        ];
    }

    /**
     * Kelompok tampilan stok pakan: 'grower' (grower/starter/pullet) atau 'layer' (selain itu).
     * Aturan sama dengan pengelompokan rincian stok di getFeedOutboundSummary().
     */
    public static function feedGroup(?string $name): string
    {
        return preg_match('/grower|starter|pullet/i', (string) $name) ? 'grower' : 'layer';
    }

    /**
     * Daftar jenis pakan aktif (dari feed_products, dikelola di aplikasi perjalanan) beserta koreksi stoknya (kg).
     * Key setting koreksi per jenis: koreksi_stok_pakan_{id}. Koreksi lama 'koreksi_stok_pakan' (tanpa jenis)
     * tetap dihitung dan masuk ke kelompok Layer, agar stok yang sudah disesuaikan tidak berubah.
     */
    public static function getFeedCorrectionList(): array
    {
        $list = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('feed_products')) {
            foreach (DB::table('feed_products')->where('is_active', 1)->orderBy('name')->get(['id', 'name']) as $p) {
                $list[] = [
                    'id' => $p->id,
                    'name' => $p->name,
                    'group' => self::feedGroup($p->name),
                    'kg' => \App\Models\Setting::getFloat('koreksi_stok_pakan_' . $p->id, 0.0),
                ];
            }
        }
        return $list;
    }

    /**
     * Total koreksi stok pakan (kg) per kelompok: ['layer' => x, 'grower' => y, 'total' => z]
     */
    public static function getFeedCorrectionTotals(): array
    {
        $t = ['layer' => 0.0, 'grower' => 0.0];
        foreach (self::getFeedCorrectionList() as $row) {
            $t[$row['group']] += $row['kg'];
        }
        $t['layer'] += \App\Models\Setting::getFloat('koreksi_stok_pakan', 0.0); // koreksi lama
        $t['total'] = $t['layer'] + $t['grower'];
        return $t;
    }

    /**
     * Jenis pakan aktif (feed_products) untuk pilihan form & kartu stok.
     * Tiap item: ['id','name','group'].
     */
    public static function getFeedTypes(): array
    {
        return array_map(fn ($r) => ['id' => $r['id'], 'name' => $r['name'], 'group' => $r['group']], self::getFeedCorrectionList());
    }

    /**
     * Nama jenis pakan untuk pilihan di form gudang: semua jenis aktif di data master,
     * ditambah Starter/Finisher (varian lama) bila belum ada di master.
     */
    public static function getFeedOptionNames(): array
    {
        $names = array_column(self::getFeedTypes(), 'name');
        foreach (['Pakan Starter', 'Pakan Finisher'] as $extra) {
            if (!in_array(strtolower($extra), array_map('strtolower', $names), true)) {
                $names[] = $extra;
            }
        }
        return $names;
    }

    /**
     * Palet warna kartu stok per jenis pakan (bergilir). Semua kelas ditulis utuh agar terbaca Tailwind.
     */
    public static function feedPalette(int $index): array
    {
        $p = [
            ['grad' => 'from-emerald-50', 'soft' => 'bg-emerald-50/70', 'border' => 'border-emerald-200/80', 'line' => 'border-emerald-100', 'title' => 'text-emerald-800', 'val' => 'text-emerald-700', 'chip' => 'bg-emerald-100 text-emerald-700', 'badge' => 'bg-emerald-50 text-emerald-700 border-emerald-200'],
            ['grad' => 'from-sky-50', 'soft' => 'bg-sky-50/70', 'border' => 'border-sky-200/80', 'line' => 'border-sky-100', 'title' => 'text-sky-800', 'val' => 'text-sky-700', 'chip' => 'bg-sky-100 text-sky-700', 'badge' => 'bg-sky-50 text-sky-700 border-sky-200'],
            ['grad' => 'from-amber-50', 'soft' => 'bg-amber-50/70', 'border' => 'border-amber-200/80', 'line' => 'border-amber-100', 'title' => 'text-amber-800', 'val' => 'text-amber-700', 'chip' => 'bg-amber-100 text-amber-700', 'badge' => 'bg-amber-50 text-amber-700 border-amber-200'],
            ['grad' => 'from-violet-50', 'soft' => 'bg-violet-50/70', 'border' => 'border-violet-200/80', 'line' => 'border-violet-100', 'title' => 'text-violet-800', 'val' => 'text-violet-700', 'chip' => 'bg-violet-100 text-violet-700', 'badge' => 'bg-violet-50 text-violet-700 border-violet-200'],
            ['grad' => 'from-teal-50', 'soft' => 'bg-teal-50/70', 'border' => 'border-teal-200/80', 'line' => 'border-teal-100', 'title' => 'text-teal-800', 'val' => 'text-teal-700', 'chip' => 'bg-teal-100 text-teal-700', 'badge' => 'bg-teal-50 text-teal-700 border-teal-200'],
            ['grad' => 'from-orange-50', 'soft' => 'bg-orange-50/70', 'border' => 'border-orange-200/80', 'line' => 'border-orange-100', 'title' => 'text-orange-800', 'val' => 'text-orange-700', 'chip' => 'bg-orange-100 text-orange-700', 'badge' => 'bg-orange-50 text-orange-700 border-orange-200'],
        ];
        return $p[$index % count($p)];
    }

    /**
     * Rincian stok pakan per jenis. Setiap transaksi (masuk, konsumsi, terjual, keluar manual) dimasukkan ke
     * jenis yang namanya sama; kalau tidak cocok, ke jenis pertama dalam kelompok yang sama (Layer/Grower),
     * dan terakhir ke 'Pakan Lainnya'. Total semua jenis sama dengan total gudang.
     */
    private static function buildFeedPerType($startDate, $endDate, float $kgPerKarung, \Closure $convertStockToKg): array
    {
        $types = self::getFeedCorrectionList();
        $period = ($startDate && $endDate);

        $zero = ['purchased_kg' => 0.0, 'consumption_kg' => 0.0, 'karung_sold' => 0.0, 'kg_sold' => 0.0, 'manual_keluar_kg' => 0.0, 'correction_kg' => 0.0];
        $buckets = [];
        foreach ($types as $t) {
            $buckets[$t['id']] = ['key' => $t['id'], 'name' => $t['name'], 'group' => $t['group']] + $zero;
        }
        $buckets['lainnya'] = ['key' => 'lainnya', 'name' => 'Pakan Lainnya', 'group' => 'layer'] + $zero;

        $resolve = function (?string $raw) use ($types) {
            $n = strtolower(trim(preg_replace('/^\s*konsumsi pakan:\s*/i', '', (string) $raw)));
            foreach ($types as $t) {
                if ($n !== '' && strtolower($t['name']) === $n) return $t['id'];
            }
            foreach ($types as $t) {
                if ($n !== '' && str_contains($n, strtolower($t['name']))) return $t['id'];
            }
            $g = self::feedGroup($raw);
            foreach ($types as $t) {
                if ($t['group'] === $g) return $t['id'];
            }
            return 'lainnya';
        };

        // Penjualan pakan
        $sold = DB::table('sale_items')->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sales.category', 'pakan')
            ->when($period, fn ($q) => $q->whereBetween('sales.date', [$startDate, $endDate]))
            ->groupBy('sale_items.item_name', 'sale_items.unit')
            ->selectRaw('sale_items.item_name as name, sale_items.unit as unit, SUM(sale_items.quantity) as qty')->get();
        foreach ($sold as $r) {
            $k = $resolve($r->name);
            if (strtolower($r->unit) === 'karung') $buckets[$k]['karung_sold'] += (float) $r->qty;
            elseif (strtolower($r->unit) === 'kg') $buckets[$k]['kg_sold'] += (float) $r->qty;
        }

        // Konsumsi kandang
        $cons = FeedConsumption::query()
            ->when($period, fn ($q) => $q->whereBetween('date', [$startDate, $endDate]))
            ->groupBy('feed_name')->selectRaw('feed_name, SUM(quantity_kg) as kg')->get();
        foreach ($cons as $r) {
            $buckets[$resolve($r->feed_name)]['consumption_kg'] += (float) $r->kg;
        }

        // Pakan masuk (FarmStock)
        $masuk = FarmStock::whereRaw('LOWER(category) = ?', ['pakan'])->whereRaw('LOWER(type) = ?', ['masuk'])
            ->when($period, fn ($q) => $q->whereBetween('date', [$startDate, $endDate]))->get();
        foreach ($masuk as $row) {
            $buckets[$resolve($row->item_name)]['purchased_kg'] += $convertStockToKg($row);
        }

        // Keluar manual (di luar konsumsi otomatis)
        $keluar = FarmStock::whereRaw('LOWER(category) = ?', ['pakan'])->whereRaw('LOWER(type) = ?', ['keluar'])
            ->where(function ($q) { $q->whereNull('notes')->orWhere('notes', 'not like', '[AUTO-KONSUMSI]%'); })
            ->when($period, fn ($q) => $q->whereBetween('date', [$startDate, $endDate]))->get();
        foreach ($keluar as $row) {
            $buckets[$resolve($row->item_name)]['manual_keluar_kg'] += $convertStockToKg($row);
        }

        // Koreksi stok (hanya stok keseluruhan, bukan per periode)
        if (!$period) {
            foreach ($types as $t) {
                $buckets[$t['id']]['correction_kg'] += $t['kg'];
            }
            $legacy = \App\Models\Setting::getFloat('koreksi_stok_pakan', 0.0); // koreksi lama tanpa jenis -> Layer
            if ($legacy != 0.0) {
                $target = 'lainnya';
                foreach ($types as $t) {
                    if ($t['group'] === 'layer') { $target = $t['id']; break; }
                }
                $buckets[$target]['correction_kg'] += $legacy;
            }
        }

        $out = [];
        foreach ($buckets as $b) {
            $b['sold_in_kg'] = ($b['karung_sold'] * $kgPerKarung) + $b['kg_sold'];
            $b['purchased_kg'] += $b['correction_kg'];
            $b['total_keluar_kg'] = $b['consumption_kg'] + $b['sold_in_kg'] + $b['manual_keluar_kg'];
            $b['stock_kg'] = round($b['purchased_kg'] - $b['total_keluar_kg'], 1);
            $b['stock_karung'] = round($b['stock_kg'] / $kgPerKarung, 1);
            $b['purchased_karung'] = round($b['purchased_kg'] / $kgPerKarung, 1);
            $b['total_keluar_karung'] = round($b['total_keluar_kg'] / $kgPerKarung, 1);
            $b['consumption_karung'] = round($b['consumption_kg'] / $kgPerKarung, 1);
            // 'Pakan Lainnya' hanya tampil kalau ada isinya
            if ($b['key'] === 'lainnya' && abs($b['purchased_kg']) + abs($b['total_keluar_kg']) < 0.05) continue;
            $out[] = $b;
        }
        return $out;
    }

    /**
     * Ringkasan Barang Keluar Pakan (Penjualan nochifram + Konsumsi Ayam Kandang)
     */
    public static function getFeedOutboundSummary($startDate = null, $endDate = null)
    {
        // 1. Penjualan Pakan (Karung & Kg)
        $queryKarung = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sales.category', 'pakan')
            ->where('sale_items.unit', 'Karung');

        $queryKg = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sales.category', 'pakan')
            ->where('sale_items.unit', 'Kg');

        $queryRevenue = DB::table('sales')
            ->where('category', 'pakan');

        if ($startDate && $endDate) {
            $queryKarung->whereBetween('sales.date', [$startDate, $endDate]);
            $queryKg->whereBetween('sales.date', [$startDate, $endDate]);
            $queryRevenue->whereBetween('sales.date', [$startDate, $endDate]);
        }

        $karungSold = (float) $queryKarung->sum('sale_items.quantity');
        $kgSold = (float) $queryKg->sum('sale_items.quantity');
        $totalRevenue = (float) $queryRevenue->sum('sales.total_amount');

        // Konversi Karung ke Kg sesuai setting database
        $kgPerKarung = \App\Models\Setting::getKgPerKarung();
        $soldInKg = ($karungSold * $kgPerKarung) + $kgSold;

        // 2. Konsumsi Pakan oleh Ayam di Kandang
        $consQuery = FeedConsumption::query();
        if ($startDate && $endDate) {
            $consQuery->whereBetween('date', [$startDate, $endDate]);
        }
        $consumptionKg = (float) $consQuery->sum('quantity_kg');
        $consumptionKarung = round($consumptionKg / $kgPerKarung, 1);

        // Helper konversi kuantitas stok pakan ke Kg sesuai satuan (Karung/Sak = x kgPerKarung, Ton = x 1000, Kg = x 1)
        $convertStockToKg = function ($item) use ($kgPerKarung) {
            $qty = (float) $item->quantity;
            $u = strtolower(trim($item->unit ?? ''));
            if (in_array($u, ['karung', 'sak', 'krg'])) {
                return $qty * $kgPerKarung;
            } elseif ($u === 'ton') {
                return $qty * 1000;
            }
            return $qty;
        };

        // 3. Pakan Masuk MURNI dari input riil FarmStock (tanpa hardcoded fake baseline)
        $stockMasukQuery = FarmStock::whereRaw('LOWER(category) = ?', ['pakan'])->whereRaw('LOWER(type) = ?', ['masuk']);
        if ($startDate && $endDate) {
            $stockMasukQuery->whereBetween('date', [$startDate, $endDate]);
        }
        $purchasedKg = (float) $stockMasukQuery->get()->sum($convertStockToKg);
        // Koreksi sinkron gudang (Master > Pengaturan), hanya stok keseluruhan
        $feedCorr = ['layer' => 0.0, 'grower' => 0.0, 'total' => 0.0];
        if (!($startDate && $endDate)) {
            $feedCorr = self::getFeedCorrectionTotals();
            $purchasedKg += $feedCorr['total'];
        }
        $purchasedKarung = round($purchasedKg / $kgPerKarung, 1);

        // 4. Mutasi manual keluar di FarmStock jika ada
        $stockKeluarQuery = FarmStock::whereRaw('LOWER(category) = ?', ['pakan'])
            ->whereRaw('LOWER(type) = ?', ['keluar'])
            ->where(function($q) {
                $q->whereNull('notes')
                  ->orWhere('notes', 'not like', '[AUTO-KONSUMSI]%');
            });
            
        if ($startDate && $endDate) {
            $stockKeluarQuery->whereBetween('date', [$startDate, $endDate]);
        }
        $manualKeluarKg = (float) $stockKeluarQuery->get()->sum($convertStockToKg);

        // Total Pakan Keluar (Konsumsi Kandang + Penjualan Luar + Manual Keluar Gudang)
        $totalKeluarKg = $consumptionKg + $soldInKg + $manualKeluarKg;
        
        $totalKeluarKarung = round($totalKeluarKg / $kgPerKarung, 1);

        // Sisa stok pakan (bisa minus / defisit jika belum ada input pakan masuk)
        $currentStockKg = round($purchasedKg - $totalKeluarKg, 1);
        $currentStockKarung = round($currentStockKg / $kgPerKarung, 1);

        // 5. Breakdown Per Jenis Pakan (Pakan Layer vs Pakan Grower / Starter)
        // A. Penjualan Grower / Starter
        $karungSoldGrower = (float) (DB::table('sale_items')->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sales.category', 'pakan')->where('sale_items.unit', 'Karung')
            ->where(function($q){ $q->where('sale_items.item_name', 'like', '%grower%')->orWhere('sale_items.item_name', 'like', '%starter%')->orWhere('sale_items.item_name', 'like', '%pullet%'); })
            ->when($startDate && $endDate, function($q) use ($startDate, $endDate) { $q->whereBetween('sales.date', [$startDate, $endDate]); })
            ->sum('sale_items.quantity'));
        $kgSoldGrower = (float) (DB::table('sale_items')->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->where('sales.category', 'pakan')->where('sale_items.unit', 'Kg')
            ->where(function($q){ $q->where('sale_items.item_name', 'like', '%grower%')->orWhere('sale_items.item_name', 'like', '%starter%')->orWhere('sale_items.item_name', 'like', '%pullet%'); })
            ->when($startDate && $endDate, function($q) use ($startDate, $endDate) { $q->whereBetween('sales.date', [$startDate, $endDate]); })
            ->sum('sale_items.quantity'));
        $soldInKgGrower = ($karungSoldGrower * $kgPerKarung) + $kgSoldGrower;

        $karungSoldLayer = max(0, $karungSold - $karungSoldGrower);
        $kgSoldLayer = max(0, $kgSold - $kgSoldGrower);
        $soldInKgLayer = max(0, $soldInKg - $soldInKgGrower);

        // B. Konsumsi Grower vs Layer
        $consumptionKgGrower = (float) (FeedConsumption::query()
            ->where(function($q){ $q->where('feed_name', 'like', '%grower%')->orWhere('feed_name', 'like', '%starter%')->orWhere('feed_name', 'like', '%pullet%'); })
            ->when($startDate && $endDate, function($q) use ($startDate, $endDate) { $q->whereBetween('date', [$startDate, $endDate]); })
            ->sum('quantity_kg'));
        $consumptionKarungGrower = round($consumptionKgGrower / $kgPerKarung, 1);

        $consumptionKgLayer = max(0, $consumptionKg - $consumptionKgGrower);
        $consumptionKarungLayer = round($consumptionKgLayer / $kgPerKarung, 1);

        // C. Pembelian / Masuk Grower vs Layer
        $purchasedKgGrower = (float) (FarmStock::whereRaw('LOWER(category) = ?', ['pakan'])->whereRaw('LOWER(type) = ?', ['masuk'])
            ->where(function($q){ $q->where('item_name', 'like', '%grower%')->orWhere('item_name', 'like', '%starter%')->orWhere('item_name', 'like', '%pullet%'); })
            ->when($startDate && $endDate, function($q) use ($startDate, $endDate) { $q->whereBetween('date', [$startDate, $endDate]); })
            ->get()
            ->sum($convertStockToKg));
        $purchasedKgGrower += $feedCorr['grower']; // koreksi jenis grower/starter; sisanya otomatis ke Layer (total - grower)
        $purchasedKarungGrower = round($purchasedKgGrower / $kgPerKarung, 1);

        $purchasedKgLayer = max(0, $purchasedKg - $purchasedKgGrower);
        $purchasedKarungLayer = round($purchasedKgLayer / $kgPerKarung, 1);

        // D. Manual Keluar Grower vs Layer
        $manualKeluarKgGrower = (float) (FarmStock::whereRaw('LOWER(category) = ?', ['pakan'])->whereRaw('LOWER(type) = ?', ['keluar'])
            ->where(function($q){ $q->whereNull('notes')->orWhere('notes', 'not like', '[AUTO-KONSUMSI]%'); })
            ->where(function($q){ $q->where('item_name', 'like', '%grower%')->orWhere('item_name', 'like', '%starter%')->orWhere('item_name', 'like', '%pullet%'); })
            ->when($startDate && $endDate, function($q) use ($startDate, $endDate) { $q->whereBetween('date', [$startDate, $endDate]); })
            ->get()
            ->sum($convertStockToKg));

        $manualKeluarKgLayer = max(0, $manualKeluarKg - $manualKeluarKgGrower);

        // E. Total Keluar & Sisa Stok Grower vs Layer
        $totalKeluarKgGrower = $consumptionKgGrower + $soldInKgGrower + $manualKeluarKgGrower;
        $totalKeluarKarungGrower = round($totalKeluarKgGrower / $kgPerKarung, 1);
        $currentStockKgGrower = round($purchasedKgGrower - $totalKeluarKgGrower, 1);
        $currentStockKarungGrower = round($currentStockKgGrower / $kgPerKarung, 1);

        $totalKeluarKgLayer = $consumptionKgLayer + $soldInKgLayer + $manualKeluarKgLayer;
        $totalKeluarKarungLayer = round($totalKeluarKgLayer / $kgPerKarung, 1);
        $currentStockKgLayer = round($purchasedKgLayer - $totalKeluarKgLayer, 1);
        $currentStockKarungLayer = round($currentStockKgLayer / $kgPerKarung, 1);

        // 6. Rincian per JENIS pakan (otomatis dari feed_products: jenis baru langsung ikut)
        $perJenis = self::buildFeedPerType($startDate, $endDate, $kgPerKarung, $convertStockToKg);

        return [
            'per_jenis' => $perJenis,
            'karung_sold' => $karungSold,
            'kg_sold' => $kgSold,
            'sold_in_kg' => $soldInKg,
            'total_revenue' => $totalRevenue,
            'consumption_kg' => $consumptionKg,
            'consumption_karung' => $consumptionKarung,
            'purchased_kg' => $purchasedKg,
            'purchased_karung' => $purchasedKarung,
            'total_keluar_kg' => $totalKeluarKg,
            'total_keluar_karung' => $totalKeluarKarung,
            'current_stock_kg' => $currentStockKg,
            'current_stock_karung' => $currentStockKarung,

            // Layer Breakdown
            'purchased_kg_layer' => $purchasedKgLayer,
            'purchased_karung_layer' => $purchasedKarungLayer,
            'consumption_kg_layer' => $consumptionKgLayer,
            'consumption_karung_layer' => $consumptionKarungLayer,
            'karung_sold_layer' => $karungSoldLayer,
            'kg_sold_layer' => $kgSoldLayer,
            'sold_in_kg_layer' => $soldInKgLayer,
            'total_keluar_kg_layer' => $totalKeluarKgLayer,
            'total_keluar_karung_layer' => $totalKeluarKarungLayer,
            'current_stock_kg_layer' => $currentStockKgLayer,
            'current_stock_karung_layer' => $currentStockKarungLayer,

            // Grower / Starter Breakdown
            'purchased_kg_grower' => $purchasedKgGrower,
            'purchased_karung_grower' => $purchasedKarungGrower,
            'consumption_kg_grower' => $consumptionKgGrower,
            'consumption_karung_grower' => $consumptionKarungGrower,
            'karung_sold_grower' => $karungSoldGrower,
            'kg_sold_grower' => $kgSoldGrower,
            'sold_in_kg_grower' => $soldInKgGrower,
            'total_keluar_kg_grower' => $totalKeluarKgGrower,
            'total_keluar_karung_grower' => $totalKeluarKarungGrower,
            'current_stock_kg_grower' => $currentStockKgGrower,
            'current_stock_karung_grower' => $currentStockKarungGrower,
        ];
    }

    /**
     * Ambil Riwayat Penjualan Barang Keluar dari tabel sales + sale_items
     */
    public static function getSalesTransactions($category = null, $startDate = null, $endDate = null, $limit = 50)
    {
        $query = DB::table('sale_items')
            ->join('sales', 'sale_items.sale_id', '=', 'sales.id')
            ->select(
                'sales.id as sale_id',
                'sales.invoice_no',
                'sales.date',
                'sales.category',
                'sales.customer_name',
                'sales.customer_phone',
                'sales.payment_method',
                'sales.payment_status',
                'sales.notes',
                'sales.created_at',
                'sale_items.item_name',
                'sale_items.unit',
                'sale_items.quantity',
                'sale_items.unit_price',
                'sale_items.total_price'
            );

        if (\Illuminate\Support\Facades\Schema::hasTable('users')) {
            $query->leftJoin('users', 'sales.user_id', '=', 'users.id');
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'name')) {
                $query->addSelect('users.name as user_name');
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'username')) {
                $query->addSelect('users.username as user_username');
            }
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('trips')) {
            $query->leftJoin('trips', 'sales.trip_id', '=', 'trips.id');
            if (\Illuminate\Support\Facades\Schema::hasTable('users') && \Illuminate\Support\Facades\Schema::hasColumn('trips', 'user_id')) {
                $query->leftJoin('users as trip_users', 'trips.user_id', '=', 'trip_users.id');
                if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'username')) {
                    $query->addSelect('trip_users.username as trip_user_username');
                }
                if (\Illuminate\Support\Facades\Schema::hasColumn('users', 'name')) {
                    $query->addSelect('trip_users.name as trip_user_name');
                }
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('trips', 'trip_code')) {
                $query->addSelect('trips.trip_code');
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('trips', 'vehicle')) {
                $query->addSelect('trips.vehicle as driver_name');
            } elseif (\Illuminate\Support\Facades\Schema::hasColumn('trips', 'driver_name')) {
                $query->addSelect('trips.driver_name');
            }
            if (\Illuminate\Support\Facades\Schema::hasColumn('trips', 'route')) {
                $query->addSelect('trips.route as destination');
            } elseif (\Illuminate\Support\Facades\Schema::hasColumn('trips', 'destination')) {
                $query->addSelect('trips.destination');
            }
        }

        $query->orderBy('sales.date', 'desc')
            ->orderBy('sales.id', 'desc');

        if ($category) {
            $query->where('sales.category', $category);
        }

        if ($startDate && $endDate) {
            $query->whereBetween('sales.date', [$startDate, $endDate]);
        }

        if ($limit) {
            $query->limit($limit);
        }

        return $query->get();
    }

    /**
     * Ambil Riwayat Distribusi Armada (Trips)
     */
    public static function getTripOutbounds($type = null, $limit = 10)
    {
        $query = DB::table('trips')
            ->select(
                'id',
                'trip_code',
                'date',
                'type',
                'vehicle',
                'route',
                'initial_peti',
                'initial_kg',
                'initial_weight',
                'peti_returned',
                'kiloan_returned',
                'status',
                'created_at'
            )
            ->orderBy('date', 'desc')
            ->orderBy('id', 'desc');

        if ($type) {
            $query->where('type', $type);
        }

        if ($limit) {
            $query->limit($limit);
        }

        return $query->get();
    }
}
