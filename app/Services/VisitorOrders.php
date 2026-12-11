<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Models\Cafe;
use App\Models\User;
use App\Services\Pos\PosMoney;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class VisitorOrders
{
    /**
     * @param  array<string, mixed>  $data
     * @return array{order: array<string, mixed>, replayed: bool}
     */
    public function place(User $visitor, array $data): array
    {
        $code = $this->codeFor($visitor, (int) $data['cafe_id'], $data['idempotency_key']);

        try {
            return DB::transaction(function () use ($visitor, $data, $code): array {
                $account = User::query()->lockForUpdate()->findOrFail($visitor->id);
                abort_unless($account->role === UserRole::VISITOR->value
                    && $account->deactivated_at === null && $account->hasVerifiedEmail(), 403);

                $cafe = Cafe::query()->lockForUpdate()->find($data['cafe_id']);
                abort_unless($cafe, 404);

                $quantities = collect($data['items'])->mapWithKeys(
                    fn (array $item): array => [(int) $item['menu_item_id'] => (int) $item['quantity']],
                )->sortKeys()->all();
                $existing = DB::table('orders')->where('order_code', $code)->where('user_id', $account->id)->first();

                if ($existing !== null) {
                    $savedQuantities = DB::table('order_items')->where('order_id', $existing->id)
                        ->orderBy('menu_item_id')->pluck('quantity', 'menu_item_id')->map(fn ($quantity): int => (int) $quantity)->all();
                    abort_if($savedQuantities !== $quantities
                        || $existing->order_type !== $data['order_type']
                        || (int) $existing->table_id !== (int) ($data['table_id'] ?? 0)
                        || $existing->note !== ($data['note'] ?? null), 409, 'Referensi pesanan sudah digunakan untuk isi yang berbeda.');

                    return ['order' => $this->summary($existing), 'replayed' => true];
                }

                abort_unless($cafe->canReceiveNewOperations() && $cafe->is_open, 422,
                    'Gerai tidak menerima pesanan saat ini.');

                $tableId = $data['table_id'] ?? null;
                if ($tableId !== null) {
                    $table = DB::table('cafe_tables')->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
                        ->where('cafe_tables.id', $tableId)->where('table_zones.cafe_id', $cafe->id)
                        ->where('cafe_tables.status', 'available')->lockForUpdate()->first(['cafe_tables.id']);
                    if ($table === null) {
                        throw ValidationException::withMessages(['table_id' => 'Meja tidak tersedia di gerai ini.']);
                    }
                }

                $taxBasisPoints = PosMoney::taxBasisPoints();
                abort_if($taxBasisPoints === null, 503, 'Tarif pajak belum dikonfigurasi.');

                $menu = DB::table('menu_items')->where('cafe_id', $cafe->id)->where('in_stock', true)
                    ->whereNull('archived_at')->whereIn('id', array_keys($quantities))
                    ->orderBy('id')->lockForUpdate()->get(['id', 'price']);
                if ($menu->count() !== count($quantities)) {
                    throw ValidationException::withMessages(['items' => 'Satu atau lebih menu tidak tersedia.']);
                }

                $now = now();
                $subtotal = 0;
                $lines = [];
                foreach ($menu as $item) {
                    $unit = PosMoney::minorUnits((string) $item->price);
                    $amount = $unit * $quantities[$item->id];
                    $subtotal += $amount;
                    if ($unit < 0 || $subtotal > PosMoney::MAX_MINOR) {
                        throw ValidationException::withMessages(['items' => 'Nominal pesanan di luar batas yang didukung.']);
                    }
                    $lines[] = [
                        'menu_item_id' => $item->id,
                        'quantity' => $quantities[$item->id],
                        'unit_price' => PosMoney::decimal($unit),
                        'total_price' => PosMoney::decimal($amount),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                $tax = PosMoney::tax($subtotal, $taxBasisPoints);
                $total = $subtotal + $tax;
                if ($total > PosMoney::MAX_MINOR) {
                    throw ValidationException::withMessages(['items' => 'Nominal pesanan melebihi batas.']);
                }

                $id = DB::table('orders')->insertGetId([
                    'cafe_id' => $cafe->id,
                    'user_id' => $account->id,
                    'table_id' => $tableId,
                    'order_code' => $code,
                    'order_type' => $data['order_type'],
                    'status' => 'pending',
                    'subtotal' => PosMoney::decimal($subtotal),
                    'discount_amount' => '0.00',
                    'tax_amount' => PosMoney::decimal($tax),
                    'total_amount' => PosMoney::decimal($total),
                    'note' => $data['note'] ?? null,
                    'ordered_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                DB::table('order_items')->insert(array_map(
                    fn (array $line): array => ['order_id' => $id, ...$line], $lines,
                ));

                return [
                    'order' => $this->summary(DB::table('orders')->find($id)),
                    'replayed' => false,
                ];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = DB::table('orders')->where('order_code', $code)->where('user_id', $visitor->id)->first();
            if ($existing === null) {
                throw $exception;
            }

            return $this->place($visitor, $data);
        }
    }

    public function codeFor(User $visitor, int $cafeId, string $reference): string
    {
        return 'VIS-'.strtoupper(substr(hash_hmac('sha256',
            $visitor->id.':'.$cafeId.':'.$reference, config('app.key')), 0, 24));
    }

    /** @return array<string, mixed> */
    private function summary(object $order): array
    {
        return [
            'id' => (int) $order->id,
            'code' => $order->order_code,
            'cafeId' => (int) $order->cafe_id,
            'status' => $order->status,
            'paymentStatus' => DB::table('payments')->where('order_id', $order->id)
                ->orderByDesc('id')->value('status') ?? 'unpaid',
            'paymentMethod' => 'cash_on_site',
            'subtotalMinor' => PosMoney::minorUnits((string) $order->subtotal),
            'taxMinor' => PosMoney::minorUnits((string) $order->tax_amount),
            'totalMinor' => PosMoney::minorUnits((string) $order->total_amount),
            'orderedAt' => $order->ordered_at,
        ];
    }
}
