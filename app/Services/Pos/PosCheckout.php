<?php

namespace App\Services\Pos;

use App\Models\Cafe;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

class PosCheckout
{
    public function __construct(private PosShifts $shifts) {}

    /**
     * @param  array{idempotency_key: string, pos_session_id: int|string, held_order_id?: int|string|null, order_type: string, table_id?: int|string|null, note?: string|null, cash_received: string, expected_total_minor: int|string, items: list<array{menu_item_id: int|string, quantity: int|string}>}  $data
     * @return array{receipt: array<string, mixed>, replayed: bool}
     */
    public function complete(User $cashier, Cafe $cafe, array $data): array
    {
        $orderCode = $this->orderCode($cashier, $cafe, $data['idempotency_key']);
        $quantities = $this->quantities($data['items']);
        $heldId = isset($data['held_order_id']) ? (int) $data['held_order_id'] : null;
        $tableId = isset($data['table_id']) ? (int) $data['table_id'] : null;
        $note = $data['note'] ?? null;
        $cashReceived = PosMoney::minorUnits($data['cash_received']);
        $expectedTotal = (int) $data['expected_total_minor'];

        try {
            return DB::transaction(function () use ($cashier, $cafe, $data, $orderCode, $quantities, $tableId, $note, $cashReceived, $expectedTotal, $heldId): array {
                $currentCashier = $this->shifts->lockCashier($cashier, $cafe);

                $existing = $this->findOrder($currentCashier, $cafe, $orderCode);

                if ($existing !== null) {
                    return $this->replay($existing, $cafe, $data['order_type'], $quantities, $tableId, $note, $cashReceived, $expectedTotal, $heldId);
                }

                $this->shifts->lockActive($currentCashier, $cafe, (int) $data['pos_session_id']);

                if ($heldId !== null) {
                    $held = DB::table('orders')->where('cafe_id', $cafe->id)->lockForUpdate()->find($heldId);
                    abort_unless($held, 404);
                    abort_unless($held->status === 'held', 409, 'Pesanan tertahan sudah diproses.');
                    abort_if(
                        array_column($this->savedItems($held), 'quantity', 'id') !== $quantities
                        || $held->order_type !== $data['order_type']
                        || ($held->table_id === null ? null : (int) $held->table_id) !== $tableId
                        || $held->note !== $note,
                        409,
                        'Pulihkan kembali pesanan tertahan sebelum membayar.',
                    );
                }

                [$table, $lines, $subtotal, $tax, $total] = $this->price($cafe, $tableId, $quantities);
                $now = now();

                if ($total !== $expectedTotal) {
                    throw ValidationException::withMessages(['expected_total_minor' => 'Total pesanan berubah. Periksa ulang harga sebelum membayar.']);
                }

                if ($cashReceived < $total) {
                    throw ValidationException::withMessages(['cash_received' => 'Uang tunai yang diterima belum mencukupi.']);
                }

                $attributes = [
                    'cafe_id' => $cafe->id,
                    'cashier_id' => $currentCashier->id,
                    'pos_session_id' => (int) $data['pos_session_id'],
                    'table_id' => $tableId,
                    'order_code' => $orderCode,
                    'order_type' => $data['order_type'],
                    'status' => 'completed',
                    'subtotal' => PosMoney::decimal($subtotal),
                    'discount_amount' => '0.00',
                    'tax_amount' => PosMoney::decimal($tax),
                    'total_amount' => PosMoney::decimal($total),
                    'note' => $note,
                    'ordered_at' => $now,
                    'updated_at' => $now,
                ];

                if ($heldId === null) {
                    $orderId = DB::table('orders')->insertGetId([...$attributes, 'created_at' => $now]);
                } else {
                    $orderId = $heldId;
                    $updated = DB::table('orders')->where('cafe_id', $cafe->id)->where('id', $heldId)
                        ->where('status', 'held')->update($attributes);
                    abort_unless($updated === 1, 409, 'Pesanan tertahan sudah diproses.');
                }

                if ($heldId === null) {
                    DB::table('order_items')->insert(array_map(fn (array $line): array => ['order_id' => $orderId, ...$line], $lines));
                } else {
                    foreach ($lines as $line) {
                        DB::table('order_items')->where('order_id', $heldId)->where('menu_item_id', $line['menu_item_id'])->update([
                            'unit_price' => $line['unit_price'],
                            'total_price' => $line['total_price'],
                            'updated_at' => $now,
                        ]);
                    }
                }

                DB::table('payments')->insert([
                    'order_id' => $orderId,
                    'method' => 'cash',
                    'status' => 'paid',
                    'amount' => PosMoney::decimal($total),
                    'cash_received' => PosMoney::decimal($cashReceived),
                    'paid_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $order = $this->findOrder($currentCashier, $cafe, $orderCode)
                    ?? throw new LogicException('The checkout did not persist an order with a paid cash payment.');

                return [
                    'receipt' => $this->receipt($order, $cafe, $this->savedItems($order), $table),
                    'replayed' => false,
                ];
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = $this->findOrder($cashier, $cafe, $orderCode);

            if ($existing === null) {
                throw $exception;
            }

            return $this->replay($existing, $cafe, $data['order_type'], $quantities, $tableId, $note, $cashReceived, $expectedTotal, $heldId);
        }
    }

    public function hold(User $cashier, Cafe $cafe, array $data): array
    {
        return DB::transaction(function () use ($cashier, $cafe, $data): array {
            $this->shifts->lockCashier($cashier, $cafe);
            $tableId = isset($data['table_id']) ? (int) $data['table_id'] : null;
            [, $lines, $subtotal, $tax, $total] = $this->price($cafe, $tableId, $this->quantities($data['items']));
            $now = now();
            $id = DB::table('orders')->insertGetId([
                'cafe_id' => $cafe->id,
                'cashier_id' => $cashier->id,
                'table_id' => $tableId,
                'order_code' => 'HLD-'.Str::ulid(),
                'order_type' => $data['order_type'],
                'status' => 'held',
                'subtotal' => PosMoney::decimal($subtotal),
                'tax_amount' => PosMoney::decimal($tax),
                'total_amount' => PosMoney::decimal($total),
                'note' => $data['note'] ?? null,
                'ordered_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('order_items')->insert(array_map(fn (array $line): array => ['order_id' => $id, ...$line], $lines));

            return $this->held($cafe, $id);
        }, attempts: 3);
    }

    public function held(Cafe $cafe, int $id): array
    {
        $order = DB::table('orders')->useWritePdo()->where('cafe_id', $cafe->id)->where('status', 'held')->find($id);
        abort_unless($order, 404, 'Pesanan tertahan sudah tidak tersedia.');

        return [
            'id' => (int) $order->id,
            'orderCode' => $order->order_code,
            'orderType' => $order->order_type,
            'tableId' => $order->table_id === null ? null : (int) $order->table_id,
            'note' => $order->note,
            'items' => $this->savedItems($order),
            'totalMinor' => PosMoney::minorUnits((string) $order->total_amount),
        ];
    }

    public function recover(User $cashier, Cafe $cafe, string $reference): ?array
    {
        $order = $this->findOrder($cashier, $cafe, $this->orderCode($cashier, $cafe, $reference));

        return $order === null ? null : $this->storedReceipt($order, $cafe);
    }

    public function reprint(Cafe $cafe, int $id): array
    {
        $latestPayment = DB::table('payments as latest')
            ->selectRaw('MAX(latest.id)')->whereColumn('latest.order_id', 'orders.id');
        $order = $this->paidOrders($cafe)->where('orders.id', $id)
            ->where('payments.id', '=', $latestPayment)
            ->where(function (Builder $query): void {
                $query->whereNotNull('orders.pos_session_id')
                    ->orWhereNotNull('orders.cashier_id')
                    ->orWhere('orders.order_code', 'like', 'POS-%');
            })
            ->orderByDesc('payments.id')->first();
        abort_unless($order, 404);

        return $this->storedReceipt($order, $cafe);
    }

    private function storedReceipt(object $order, Cafe $cafe): array
    {
        return $this->receipt(
            $order, $cafe, $this->savedItems($order),
            $this->findTable($cafe, $order->table_id === null ? null : (int) $order->table_id),
        );
    }

    private function orderCode(User $cashier, Cafe $cafe, string $reference): string
    {
        return 'POS-'.substr(hash('sha256', $cafe->id.':'.$cashier->id.':'.strtolower($reference)), 0, 32);
    }

    /** @param list<array{menu_item_id: int|string, quantity: int|string}> $items
     * @return array<int, int>
     */
    private function quantities(array $items): array
    {
        $quantities = [];

        foreach ($items as $item) {
            $quantities[(int) $item['menu_item_id']] = (int) $item['quantity'];
        }

        ksort($quantities);

        return $quantities;
    }

    private function price(Cafe $cafe, ?int $tableId, array $quantities): array
    {
        $taxBasisPoints = PosMoney::taxBasisPoints();
        abort_if($taxBasisPoints === null, 503, 'Tarif pajak POS belum dikonfigurasi.');

        $table = $this->findTable($cafe, $tableId, lock: true);

        if ($tableId !== null && $table === null) {
            throw ValidationException::withMessages(['table_id' => 'Meja tidak tersedia di gerai ini.']);
        }

        $menu = DB::table('menu_items')
            ->where('cafe_id', $cafe->id)
            ->where('in_stock', true)
            ->whereNull('archived_at')
            ->whereIn('id', array_keys($quantities))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'price']);

        if ($menu->count() !== count($quantities)) {
            throw ValidationException::withMessages(['items' => 'Satu atau lebih item tidak tersedia di gerai ini.']);
        }

        $now = now();
        $lines = [];
        $subtotal = 0;

        foreach ($menu as $item) {
            $unitPrice = PosMoney::minorUnits((string) $item->price);
            $quantity = $quantities[$item->id];
            $lineTotal = $unitPrice * $quantity;
            $subtotal += $lineTotal;

            if ($unitPrice < 0 || $subtotal > PosMoney::MAX_MINOR) {
                throw ValidationException::withMessages(['items' => 'Nominal pesanan di luar batas yang didukung.']);
            }

            $lines[] = [
                'menu_item_id' => $item->id,
                'quantity' => $quantity,
                'unit_price' => PosMoney::decimal($unitPrice),
                'total_price' => PosMoney::decimal($lineTotal),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $tax = PosMoney::tax($subtotal, $taxBasisPoints);
        $total = $subtotal + $tax;

        if ($total > PosMoney::MAX_MINOR) {
            throw ValidationException::withMessages(['expected_total_minor' => 'Total pesanan melebihi batas.']);
        }

        return [$table, $lines, $subtotal, $tax, $total];
    }

    private function findOrder(User $cashier, Cafe $cafe, string $orderCode): ?object
    {
        return $this->paidOrders($cafe)
            ->where('orders.order_code', $orderCode)
            ->where('orders.cashier_id', $cashier->id)
            ->where('payments.method', 'cash')
            ->orderByDesc('payments.id')->first();
    }

    private function paidOrders(Cafe $cafe): Builder
    {
        return DB::table('orders')->useWritePdo()
            ->join('payments', 'payments.order_id', '=', 'orders.id')
            ->leftJoin('users as cashier', 'cashier.id', '=', 'orders.cashier_id')
            ->where('orders.cafe_id', $cafe->id)
            ->where('orders.status', 'completed')
            ->where('payments.status', 'paid')
            ->select([
                'orders.id', 'orders.cafe_id', 'orders.order_code', 'orders.order_type', 'orders.table_id', 'orders.note',
                'orders.subtotal', 'orders.discount_amount', 'orders.tax_amount', 'orders.total_amount', 'payments.cash_received',
                'payments.paid_at', 'payments.method', 'cashier.name as cashier_name',
            ]);
    }

    private function findTable(Cafe $cafe, ?int $tableId, bool $lock = false): ?object
    {
        if ($tableId === null) {
            return null;
        }

        $query = DB::table('cafe_tables')->useWritePdo()
            ->join('table_zones', 'table_zones.id', '=', 'cafe_tables.zone_id')
            ->where('cafe_tables.id', $tableId)
            ->where('table_zones.cafe_id', $cafe->id);

        return ($lock ? $query->lockForUpdate() : $query)
            ->first(['cafe_tables.table_number', 'table_zones.name as zone_name']);
    }

    /** @return list<array{id: int, name: string, quantity: int, unitPriceMinor: int, lineTotalMinor: int}> */
    private function savedItems(object $order): array
    {
        return DB::table('order_items')->useWritePdo()
            ->join('menu_items', 'menu_items.id', '=', 'order_items.menu_item_id')
            ->where('order_items.order_id', $order->id)
            ->where('menu_items.cafe_id', $order->cafe_id)
            ->orderBy('order_items.menu_item_id')
            ->get(['order_items.menu_item_id', 'menu_items.name', 'order_items.quantity', 'order_items.unit_price', 'order_items.total_price'])
            ->map(fn (object $row): array => [
                'id' => (int) $row->menu_item_id,
                'name' => $row->name,
                'quantity' => (int) $row->quantity,
                'unitPriceMinor' => PosMoney::minorUnits((string) $row->unit_price),
                'lineTotalMinor' => PosMoney::minorUnits((string) $row->total_price),
            ])->all();
    }

    /**
     * @param  array<int, int>  $quantities
     * @return array{receipt: array<string, mixed>, replayed: bool}
     */
    private function replay(object $order, Cafe $cafe, string $orderType, array $quantities, ?int $tableId, ?string $note, int $cashReceived, int $expectedTotal, ?int $heldId): array
    {
        $items = $this->savedItems($order);
        $savedQuantities = array_column($items, 'quantity', 'id');

        abort_if(
            ($heldId !== null && $heldId !== (int) $order->id)
            || $savedQuantities !== $quantities
            || $order->order_type !== $orderType
            || ($order->table_id === null ? null : (int) $order->table_id) !== $tableId
            || $order->note !== $note
            || $order->cash_received === null
            || PosMoney::minorUnits((string) $order->cash_received) !== $cashReceived
            || PosMoney::minorUnits((string) $order->total_amount) !== $expectedTotal,
            409,
            'Referensi checkout sudah dipakai untuk pesanan dengan data berbeda.',
        );

        return [
            'receipt' => $this->receipt($order, $cafe, $items, $this->findTable($cafe, $tableId)),
            'replayed' => true,
        ];
    }

    /**
     * @param  list<array{id: int, name: string, quantity: int, unitPriceMinor: int, lineTotalMinor: int}>  $items
     * @return array<string, mixed>
     */
    private function receipt(object $order, Cafe $cafe, array $items, ?object $table): array
    {
        $cashReceived = $order->cash_received === null ? null : PosMoney::minorUnits((string) $order->cash_received);
        $total = PosMoney::minorUnits((string) $order->total_amount);

        return [
            'orderId' => $order->order_code,
            'store' => ['name' => $cafe->name, 'branch' => $cafe->area],
            'cashier' => ['name' => $order->cashier_name],
            'table' => match ($order->order_type) {
                'dine-in' => $table ? "Meja #{$table->table_number} ({$table->zone_name})" : 'Tanpa meja',
                'take-away' => 'Take Away Counter',
                default => 'Delivery',
            },
            'items' => $items,
            'totals' => [
                'subtotalMinor' => PosMoney::minorUnits((string) $order->subtotal),
                'discountMinor' => PosMoney::minorUnits((string) $order->discount_amount),
                'taxMinor' => PosMoney::minorUnits((string) $order->tax_amount),
                'totalMinor' => $total,
            ],
            'paymentMethod' => $order->method,
            'paymentStatus' => 'paid',
            'cashReceivedMinor' => $cashReceived,
            'cashChangeMinor' => $cashReceived === null ? null : $cashReceived - $total,
            'paidAt' => $order->paid_at,
        ];
    }
}
