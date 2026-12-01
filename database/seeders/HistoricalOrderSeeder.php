<?php

namespace Database\Seeders;

use App\Models\AiDemoDailySale;
use App\Models\Coupon;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class HistoricalOrderSeeder extends Seeder
{
    /**
     * Populate realistic 180-day historical e-commerce orders (`orders` + `order_items`)
     * so AI Demand Forecasting trains 100% directly on real database transactions
     * without using any separate demo table.
     *
     * Preserves all existing non-HS orders and keeps `products.stock_quantity` untouched,
     * while synchronizing `products.sold_quantity` with actual delivered orders.
     */
    public function run(): void
    {
        $products = Product::where('is_active', true)->orderBy('id')->get();
        if ($products->isEmpty()) {
            return;
        }

        // Ensure a realistic pool of Vietnamese customer accounts exists
        $extraCustomers = [
            ['email' => 'nguyen.minh.tuan@gmail.com', 'name' => 'Nguyễn Minh Tuấn', 'phone' => '0903112233', 'address' => 'Số 18 Nguyễn Chí Thanh, Quận Đống Đa, Hà Nội'],
            ['email' => 'tran.bao.ngoc@gmail.com', 'name' => 'Trần Bảo Ngọc', 'phone' => '0914223344', 'address' => 'Số 215 Điện Biên Phủ, Quận Bình Thạnh, TP. Hồ Chí Minh'],
            ['email' => 'le.quoc.anh@gmail.com', 'name' => 'Lê Quốc Anh', 'phone' => '0988334455', 'address' => 'Số 56 Nguyễn Văn Linh, Quận Hải Châu, Đà Nẵng'],
            ['email' => 'pham.gia.huy@gmail.com', 'name' => 'Phạm Gia Huy', 'phone' => '0977445566', 'address' => 'Số 92 Võ Văn Ngân, TP. Thủ Đức, TP. Hồ Chí Minh'],
            ['email' => 'hoang.thu.trang@gmail.com', 'name' => 'Hoàng Thu Trang', 'phone' => '0938556677', 'address' => 'Số 104 Cầu Giấy, Quận Cầu Giấy, Hà Nội'],
            ['email' => 'do.thanh.dat@gmail.com', 'name' => 'Đỗ Thành Đạt', 'phone' => '0969667788', 'address' => 'Số 33 Lê Lợi, TP. Huế'],
            ['email' => 'bui.khanh.linh@gmail.com', 'name' => 'Bùi Khánh Linh', 'phone' => '0945778899', 'address' => 'Số 77 Trần Phú, TP. Nha Trang, Khánh Hòa'],
            ['email' => 'dang.hoang.long@gmail.com', 'name' => 'Đặng Hoàng Long', 'phone' => '0909889900', 'address' => 'Số 140 Cộng Hòa, Quận Tân Bình, TP. Hồ Chí Minh'],
        ];

        $defaultPasswordHash = Hash::make('password123');
        foreach ($extraCustomers as $c) {
            User::updateOrCreate(
                ['email' => $c['email']],
                [
                    'name' => $c['name'],
                    'phone' => $c['phone'],
                    'address' => $c['address'],
                    'role' => 'customer',
                    'is_active' => true,
                    'password' => $defaultPasswordHash,
                    'email_verified_at' => now(),
                ]
            );
        }

        $customers = User::where('role', 'customer')->where('is_active', true)->orderBy('id')->get()->values();
        if ($customers->isEmpty()) {
            return;
        }

        $couponTech500 = Coupon::where('code', 'TECH500')->first();
        $couponTech10 = Coupon::where('code', 'TECH10')->first();

        mt_srand(20261201);

        $endDate = Carbon::yesterday()->startOfDay();
        $days = 180;
        $startDate = $endDate->copy()->subDays($days - 1);

        // Realistic demand profiles across product tiers (fast gear/storage, medium components/monitors, slow high-ticket flagships)
        $profiles = [
            'GEAR-LOGI-SL2' => ['base' => 4.2, 'trend' => 0.35, 'weekend_boost' => 1.50, 'promo_elasticity' => 3.0],
            'SSD-SS-990PRO-2TB' => ['base' => 3.8, 'trend' => 0.40, 'weekend_boost' => 1.44, 'promo_elasticity' => 2.8],
            'GEAR-STEEL-NOVAPRO' => ['base' => 2.9, 'trend' => 0.45, 'weekend_boost' => 1.46, 'promo_elasticity' => 2.9],
            'RAM-DOMINATOR-32G' => ['base' => 2.4, 'trend' => 0.18, 'weekend_boost' => 1.36, 'promo_elasticity' => 2.5],
            'GEAR-ROG-AZOTH' => ['base' => 2.1, 'trend' => 0.25, 'weekend_boost' => 1.45, 'promo_elasticity' => 2.7],
            'CPU-AMD-R7-7800X3D' => ['base' => 2.0, 'trend' => 0.45, 'weekend_boost' => 1.38, 'promo_elasticity' => 2.4],
            'VGA-MSI-4070TIS' => ['base' => 1.9, 'trend' => 0.32, 'weekend_boost' => 1.40, 'promo_elasticity' => 2.6],
            'MON-ROG-OLED27' => ['base' => 1.8, 'trend' => 0.38, 'weekend_boost' => 1.42, 'promo_elasticity' => 2.5],
            'CPU-INTEL-I914900K' => ['base' => 1.6, 'trend' => -0.28, 'weekend_boost' => 1.28, 'promo_elasticity' => 2.1],
            'MBA-13-M3' => ['base' => 1.4, 'trend' => 0.20, 'weekend_boost' => 1.36, 'promo_elasticity' => 2.3],
            'MON-SS-NEOG8' => ['base' => 1.1, 'trend' => 0.10, 'weekend_boost' => 1.32, 'promo_elasticity' => 2.2],
            'PC-ESPORT-7800X3D' => ['base' => 0.95, 'trend' => 0.28, 'weekend_boost' => 1.42, 'promo_elasticity' => 2.4],
            'ACER-HELIOS16' => ['base' => 0.80, 'trend' => 0.22, 'weekend_boost' => 1.36, 'promo_elasticity' => 2.2],
            'PC-ULTRA-4090' => ['base' => 0.78, 'trend' => 0.28, 'weekend_boost' => 1.38, 'promo_elasticity' => 2.1],
            'ROG-SCAR16-01' => ['base' => 0.72, 'trend' => 0.18, 'weekend_boost' => 1.38, 'promo_elasticity' => 2.1],
            'VGA-ROG-4090-OC' => ['base' => 0.60, 'trend' => 0.12, 'weekend_boost' => 1.34, 'promo_elasticity' => 2.0],
            'DELL-XPS14-9440' => ['base' => 0.55, 'trend' => 0.05, 'weekend_boost' => 1.28, 'promo_elasticity' => 1.9],
            'MON-DELL-U2724DE' => ['base' => 0.18, 'trend' => -0.35, 'weekend_boost' => 1.20, 'promo_elasticity' => 1.6],
            'MBP-16-M3MAX' => ['base' => 0.15, 'trend' => -0.25, 'weekend_boost' => 1.22, 'promo_elasticity' => 1.6],
        ];

        $dowFactors = [
            1 => 0.84, // Mon
            2 => 0.88, // Tue
            3 => 0.92, // Wed
            4 => 0.96, // Thu
            5 => 1.14, // Fri
            6 => 1.46, // Sat
            0 => 1.38, // Sun
        ];

        $deliveryNotes = [
            'Giao giờ hành chính, gọi trước 15 phút',
            'Kiểm tra tem niêm phong chính hãng khi nhận hàng',
            'Giao tận nơi, thanh toán tiền mặt COD',
            'Đóng gói chống sốc kỹ càng cho linh kiện điện tử',
            'Khách hàng thân thiết TechStore',
            null,
        ];

        DB::transaction(function () use (
            $products,
            $customers,
            $profiles,
            $dowFactors,
            $deliveryNotes,
            $couponTech500,
            $couponTech10,
            $startDate,
            $days
        ): void {
            // Clean up only previously seeded ORD-HS* orders (idempotent; preserves all manual/demo orders)
            Order::withTrashed()->where('order_code', 'like', 'ORD-HS%')->forceDelete();
            AiDemoDailySale::query()->delete();

            $prevResiduals = [];
            foreach ($products as $p) {
                $prevResiduals[$p->id] = 0.0;
            }

            $seqCounter = 1;
            $customerCount = $customers->count();

            for ($d = 0; $d < $days; $d++) {
                $currentDate = $startDate->copy()->addDays($d);
                $progress = $d / max(1, $days - 1);
                $dow = $currentDate->dayOfWeek;
                $dom = $currentDate->day;
                $month = $currentDate->month;

                $seasonalFactor = in_array($month, [9, 10, 11, 12], true) ? 1.15 : 1.0;
                $isCampaignWindow = in_array($dom, [1, 2, 3, 10, 11, 12, 25, 26, 27], true);
                $extraPromoRate = $isCampaignWindow ? (($dom >= 10 && $dom <= 12) ? 0.08 : 0.05) : 0.0;

                $dailyLinePool = [];

                foreach ($products as $product) {
                    $regularPrice = (float) $product->price;
                    $baseSalePrice = (float) ($product->sale_price ?? $product->price);

                    $defaultBase = $regularPrice >= 45000000 ? 0.55 : ($regularPrice >= 12000000 ? 1.5 : 3.0);
                    $profile = $profiles[$product->sku] ?? [
                        'base' => $defaultBase,
                        'trend' => 0.15,
                        'weekend_boost' => 1.35,
                        'promo_elasticity' => 2.2,
                    ];

                    $trendFactor = max(0.35, 1.0 + ($profile['trend'] * ($progress - 0.3)));
                    $dowMultiplier = ($dow === 0 || $dow === 6)
                        ? $profile['weekend_boost']
                        : ($dowFactors[$dow] ?? 1.0);

                    $promoMultiplier = 1.0 + ($extraPromoRate * $profile['promo_elasticity']);
                    $momentumAdjust = 1.0 + max(-0.20, min(0.25, 0.14 * ($prevResiduals[$product->id] ?? 0.0)));

                    $lambda = max(0.02, $profile['base'] * $trendFactor * $seasonalFactor * $dowMultiplier * $promoMultiplier * $momentumAdjust);
                    $qty = $this->samplePoisson($lambda);

                    $prevResiduals[$product->id] = ($qty - $lambda) / max(1.0, $lambda);

                    if ($qty <= 0) {
                        continue;
                    }

                    // Campaign promotional unit price
                    $unitPrice = $extraPromoRate > 0.0
                        ? round($baseSalePrice * (1.0 - ($extraPromoRate * 0.5)), -3)
                        : $baseSalePrice;

                    // Split demand into realistic per-order chunks (1-2 units for accessories, 1 unit for laptops/PCs)
                    $remaining = $qty;
                    $maxChunk = $regularPrice >= 20000000 ? 1 : 2;
                    while ($remaining > 0) {
                        $chunk = min($remaining, mt_rand(1, $maxChunk));
                        $dailyLinePool[] = [
                            'product_id' => $product->id,
                            'product_name' => $product->name,
                            'product_sku' => $product->sku,
                            'unit_price' => $unitPrice,
                            'quantity' => $chunk,
                            'total_price' => $unitPrice * $chunk,
                        ];
                        $remaining -= $chunk;
                    }
                }

                if (empty($dailyLinePool)) {
                    continue;
                }

                // Group line items into realistic multi-item customer orders (1 to 3 items per order)
                $idx = 0;
                $totalLines = count($dailyLinePool);
                $ordersBatch = [];
                $pendingOrderItems = [];

                while ($idx < $totalLines) {
                    $bundleSize = min($totalLines - $idx, mt_rand(1, 3));
                    $bundle = array_slice($dailyLinePool, $idx, $bundleSize);

                    // Ensure unique product_ids inside a single order
                    $mergedBundle = [];
                    foreach ($bundle as $bItem) {
                        $pid = $bItem['product_id'];
                        if (isset($mergedBundle[$pid])) {
                            $mergedBundle[$pid]['quantity'] += $bItem['quantity'];
                            $mergedBundle[$pid]['total_price'] = $mergedBundle[$pid]['quantity'] * $mergedBundle[$pid]['unit_price'];
                        } else {
                            $mergedBundle[$pid] = $bItem;
                        }
                    }
                    $idx += $bundleSize;

                    $customer = $customers[($seqCounter + $d) % $customerCount];
                    $orderTime = $currentDate->copy()->setTime(mt_rand(8, 21), mt_rand(0, 59), mt_rand(0, 59));
                    $deliveredTime = $orderTime->copy()->addDays(mt_rand(1, 2));

                    $subtotal = 0.0;
                    foreach ($mergedBundle as $mItem) {
                        $subtotal += $mItem['total_price'];
                    }

                    $couponId = null;
                    $discountAmount = 0.0;
                    if ($isCampaignWindow && $subtotal >= 10000000 && $couponTech500 && mt_rand(1, 100) <= 45) {
                        $couponId = $couponTech500->id;
                        $discountAmount = 500000.0;
                    } elseif ($isCampaignWindow && $subtotal >= 2000000 && $couponTech10 && mt_rand(1, 100) <= 35) {
                        $couponId = $couponTech10->id;
                        $discountAmount = min(1000000.0, round($subtotal * 0.10, -3));
                    }

                    $totalAmount = max(0.0, $subtotal - $discountAmount);
                    $orderCode = sprintf('ORD-HS%s-%05d', $currentDate->format('Ymd'), $seqCounter++);

                    $orderId = DB::table('orders')->insertGetId([
                        'order_code' => $orderCode,
                        'user_id' => $customer->id,
                        'coupon_id' => $couponId,
                        'customer_name' => $customer->name,
                        'customer_email' => $customer->email,
                        'customer_phone' => $customer->phone ?? '0901234567',
                        'shipping_address' => $customer->address ?? 'Quận 1, TP. Hồ Chí Minh',
                        'note' => $deliveryNotes[$seqCounter % count($deliveryNotes)],
                        'subtotal' => $subtotal,
                        'discount_amount' => $discountAmount,
                        'shipping_fee' => 0,
                        'total_amount' => $totalAmount,
                        'payment_method' => 'cod',
                        'payment_status' => 'paid',
                        'order_status' => 'delivered',
                        'cancelled_reason' => null,
                        'inventory_settled' => true,
                        'restocked_at' => null,
                        'created_at' => $orderTime,
                        'updated_at' => $deliveredTime,
                    ]);

                    foreach ($mergedBundle as $mItem) {
                        $pendingOrderItems[] = [
                            'order_id' => $orderId,
                            'product_id' => $mItem['product_id'],
                            'product_name' => $mItem['product_name'],
                            'product_sku' => $mItem['product_sku'],
                            'unit_price' => $mItem['unit_price'],
                            'quantity' => $mItem['quantity'],
                            'total_price' => $mItem['total_price'],
                            'created_at' => $orderTime,
                            'updated_at' => $orderTime,
                        ];
                    }
                }

                if (! empty($pendingOrderItems)) {
                    foreach (array_chunk($pendingOrderItems, 300) as $chunk) {
                        DB::table('order_items')->insert($chunk);
                    }
                }
            }

            // Synchronize products.sold_quantity with actual delivered order_items (leaving stock_quantity untouched)
            $soldTotals = DB::table('order_items as oi')
                ->join('orders as o', 'o.id', '=', 'oi.order_id')
                ->where('o.order_status', 'delivered')
                ->whereNull('o.deleted_at')
                ->select('oi.product_id', DB::raw('SUM(oi.quantity) as total_sold'))
                ->groupBy('oi.product_id')
                ->pluck('total_sold', 'product_id');

            foreach ($products as $product) {
                $actualSold = (int) ($soldTotals[$product->id] ?? 0);
                DB::table('products')->where('id', $product->id)->update(['sold_quantity' => $actualSold]);
            }
        });
    }

    private function samplePoisson(float $lambda): int
    {
        if ($lambda <= 0.0) {
            return 0;
        }

        if ($lambda > 30.0) {
            $u1 = max(1e-7, mt_rand() / mt_getrandmax());
            $u2 = max(1e-7, mt_rand() / mt_getrandmax());
            $z = sqrt(-2.0 * log($u1)) * cos(2.0 * M_PI * $u2);

            return max(0, (int) round($lambda + sqrt($lambda) * $z));
        }

        $l = exp(-$lambda);
        $k = 0;
        $p = 1.0;

        do {
            $k++;
            $u = mt_rand(1, mt_getrandmax()) / mt_getrandmax();
            $p *= $u;
        } while ($p > $l);

        return $k - 1;
    }
}
