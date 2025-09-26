<?php

namespace UserDiscounts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Carbon;
use UserDiscounts\Models\Discount;
use UserDiscounts\Models\UserDiscount;
use UserDiscounts\Models\DiscountAudit;
use UserDiscounts\Events\{DiscountAssigned, DiscountRevoked, DiscountApplied};

class DiscountManager
{
    public function __construct(protected array $config) {}

    public function assign(int $userId, int $discountId): void
    {
        // upsert to respect unique index
        UserDiscount::query()->updateOrCreate(
            ['user_id' => $userId, 'discount_id' => $discountId],
            []
        );

        DiscountAssigned::dispatch($userId, $discountId);
    }

    public function revoke(int $userId, int $discountId): void
    {
        UserDiscount::query()->where(compact('userId','discountId'))->delete();
        DiscountRevoked::dispatch($userId, $discountId);
    }

    /**
     * @return array<int, Discount>
     */
    public function eligibleFor(int $userId, $at = null): array
    {
        $now = $at ? Carbon::parse($at) : now();

        $ids = UserDiscount::query()->where('user_id', $userId)->pluck('discount_id');
        if ($ids->isEmpty()) return [];

        $discounts = Discount::query()
            ->whereIn('id', $ids)
            ->where('active', true)
            ->where(function($q) use ($now) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function($q) use ($now) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            })
            ->get()
            ->keyBy('id')
            ->all();

        // Exclude those that have reached per-user usage cap
        if (!empty($discounts)) {
            $usage = UserDiscount::query()
                ->where('user_id', $userId)
                ->whereIn('discount_id', array_keys($discounts))
                ->get()
                ->keyBy('discount_id');
            foreach ($discounts as $id => $d) {
                if (!is_null($d->per_user_usage_cap)) {
                    $count = $usage[$id]->usage_count ?? 0;
                    if ($count >= $d->per_user_usage_cap) {
                        unset($discounts[$id]);
                    }
                }
            }
        }

        return array_values($discounts);
    }

    /**
     * Apply discounts deterministically and idempotently.
     * Amount unit: **cents** (int). Returns array with breakdown.
     */
    public function apply(int $userId, int $amountCents, ?string $idempotencyKey = null): array
    {
        // Idempotency: if key exists, return previous result
        if ($idempotencyKey) {
            $existing = DiscountAudit::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existing) {
                return [
                    'original' => (int)$existing->original_amount,
                    'discounted' => (int)$existing->discounted_amount,
                    'applied' => $existing->applied,
                    'audit_id' => (int)$existing->id,
                    'idempotent' => true,
                ];
            }
        }

        return DB::transaction(function () use ($userId, $amountCents, $idempotencyKey) {
            // Lock relevant user_discount rows to prevent races
            $userDiscountRows = UserDiscount::query()
                ->where('user_id', $userId)
                ->lockForUpdate()
                ->get()
                ->keyBy('discount_id');

            $eligible = $this->eligibleFor($userId);

            // Determine stacking order
            $order = $this->config['stacking_order'] ?? ['percentage', 'fixed'];
            $maxCap = (int)($this->config['max_percentage_cap'] ?? 50);
            $rounding = $this->config['rounding'] ?? 'half_up';

            // Split by type with stable order (sort by id to be deterministic within same type)
            $byType = ['percentage' => [], 'fixed' => []];
            foreach ($eligible as $d) {
                $byType[$d->type][] = $d;
            }
            foreach ($byType as $type => &$ds) {
                usort($ds, fn($a,$b)=>$a->id <=> $b->id);
            }

            $original = $amountCents;
            $current = $amountCents;
            $applied = [];
            $totalPercent = 0.0;

            foreach ($order as $type) {
                foreach ($byType[$type] ?? [] as $d) {
                    if ($type === 'percentage') {
                        $percent = min((float)$d->value, max(0, $maxCap - $totalPercent));
                        if ($percent <= 0) continue;
                        $delta = $this->roundCents($current * ($percent / 100.0), $rounding);
                        if ($delta <= 0) continue;
                        $current -= $delta;
                        $totalPercent += $percent;
                        $applied[] = ['id' => (int)$d->id, 'type' => 'percentage', 'value' => (float)$d->value, 'amount' => $delta];
                    } else { // fixed
                        // Fixed value specified in currency units; convert to cents
                        $fixedCents = (int) round(((float)$d->value) * 100, 0);
                        $delta = min($fixedCents, $current);
                        if ($delta <= 0) continue;
                        $current -= $delta;
                        $applied[] = ['id' => (int)$d->id, 'type' => 'fixed', 'value' => $fixedCents, 'amount' => $delta];
                    }

                    // Increment usage if within cap (check again in case race changed)
                    $ud = $userDiscountRows[$d->id] ?? null;
                    if ($ud) {
                        if (!is_null($d->per_user_usage_cap)) {
                            if ($ud->usage_count >= $d->per_user_usage_cap) {
                                // This should not happen due to eligibleFor and lock, but guard anyway
                                continue;
                            }
                        }
                        $ud->usage_count += 1;
                        $ud->save();
                    }
                }
            }

            $audit = DiscountAudit::query()->create([
                'user_id' => $userId,
                'idempotency_key' => $idempotencyKey,
                'original_amount' => $original,
                'discounted_amount' => $current,
                'applied' => $applied,
            ]);

            DiscountApplied::dispatch($userId, $original, $current, $applied);

            return [
                'original' => $original,
                'discounted' => $current,
                'applied' => $applied,
                'audit_id' => (int)$audit->id,
                'idempotent' => false,
            ];
        });
    }

    protected function roundCents(float $value, string $mode): int
    {
        // $value is in cents; we need to round to nearest cent using mode.
        return match ($mode) {
            'bankers' => (int) round($value, 0, PHP_ROUND_HALF_EVEN),
            default => (int) round($value, 0, PHP_ROUND_HALF_UP),
        };
    }
}