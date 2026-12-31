<?php

namespace App\Services;

use App\Models\PriceList;
use App\Models\ProductPrice;
use App\Models\ProductUnit;
use Illuminate\Support\Collection;

/**
 * Current selling price per product unit from the default (retail) price list.
 * Prices are versioned rows: the active one has effective_from <= now and no
 * effective_to (or one in the future).
 */
class Pricing
{
    private ?int $defaultListId = null;

    public function defaultListId(): int
    {
        return $this->defaultListId ??= (int) (PriceList::where('is_default', true)->value('id') ?? PriceList::value('id'));
    }

    public function listId(string $code): int
    {
        return $code === 'retail' ? $this->defaultListId() : (int) PriceList::where('code', $code)->value('id');
    }

    /** @param  array<int>  $unitIds  @return Collection<int, string> unit id => price */
    public function forUnits(array $unitIds, string $list = 'retail'): Collection
    {
        if ($unitIds === []) {
            return collect();
        }
        $now = now();

        return ProductPrice::query()
            ->where('price_list_id', $this->listId($list))
            ->whereIn('product_unit_id', $unitIds)
            ->where('effective_from', '<=', $now)
            ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $now))
            ->orderBy('effective_from')
            ->get()
            ->mapWithKeys(fn (ProductPrice $p) => [$p->product_unit_id => (string) $p->price]);
    }

    /** Closes the current price and starts a new one (price history is kept). */
    public function setPrice(int $unitId, float $price, ?int $userId, string $list = 'retail'): void
    {
        $this->endPrice($unitId, $list);
        ProductPrice::create([
            'price_list_id' => $this->listId($list), 'product_unit_id' => $unitId,
            'price' => $price, 'effective_from' => now(), 'created_by' => $userId,
        ]);
    }

    /**
     * New retail price for one unit; the product's other units move in the same
     * proportion, so strip and piece never stay at the old price. A unit without
     * a price is priced by its size. The receiving screen previews the same rule.
     */
    public function repriceProduct(ProductUnit $unit, float $price, ?int $userId): void
    {
        $units = ProductUnit::where('product_id', $unit->product_id)->get();
        $current = $this->forUnits($units->pluck('id')->all());
        $old = (float) ($current[$unit->id] ?? 0);

        foreach ($units as $u) {
            $was = (float) ($current[$u->id] ?? 0);
            $new = match (true) {
                $u->id === $unit->id => $price,
                $old > 0 && $was > 0 => $was * $price / $old,
                default => $price * $u->factor / $unit->factor,
            };
            $new = max(0.01, round($new, 2));
            if (abs($new - $was) >= 0.005) {
                $this->setPrice($u->id, $new, $userId);
            }
        }
    }

    /** Ends the current price on a list (e.g. a wholesale price that was cleared). */
    public function endPrice(int $unitId, string $list = 'retail'): void
    {
        ProductPrice::where('price_list_id', $this->listId($list))
            ->where('product_unit_id', $unitId)
            ->whereNull('effective_to')
            ->update(['effective_to' => now()]);
    }
}
