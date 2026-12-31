<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Products\Models\Product;
use App\Models\Promotion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ImportMatchingSets extends Command
{
    protected $signature = 'sets:import {file : CSV with name, id_1..3 and cj_variant_1..3} {--market=uae} {--percent=5}';

    protected $description = 'Load matching sets, switched off, ready to be activated in Marketing > Promotions';

    public function handle(): int
    {
        $handle = is_file($this->argument('file')) ? fopen($this->argument('file'), 'r') : false;
        if ($handle === false) {
            $this->error('File not found.');

            return self::FAILURE;
        }

        $header = array_map(fn ($name) => ltrim((string) $name, "\u{FEFF}"), fgetcsv($handle, escape: ''));
        $loaded = $skipped = 0;

        while (($values = fgetcsv($handle, escape: '')) !== false) {
            $row = array_combine($header, $values);
            $targets = $this->targets($row);

            if ($targets === null) {
                $skipped++;
                $this->warn("Skipped {$row['name']}: a product or option was not found.");
                continue;
            }

            DB::transaction(function () use ($row, $targets): void {
                // is_active is only set on creation, so a re-run never switches a set on or off.
                $promotion = Promotion::query()->firstOrCreate(
                    ['type' => Promotion::TYPE_BUNDLE, 'market' => $this->option('market'), 'name' => $row['name']],
                    ['value_type' => 'percentage', 'value' => $this->option('percent'), 'promotion_intent' => 'cart_growth', 'is_active' => false],
                );
                $promotion->targets()->delete();
                $promotion->targets()->createMany($targets);
            });
            $loaded++;
        }

        $this->info("Loaded {$loaded} sets, skipped {$skipped}.");

        return $skipped === 0 ? self::SUCCESS : self::FAILURE;
    }

    /** @return list<array<string, mixed>>|null */
    private function targets(array $row): ?array
    {
        $targets = [];
        foreach ([1, 2, 3] as $n) {
            $variant = Product::query()->find($row["id_{$n}"])?->variants
                ->first(fn ($variant) => (string) ($variant->metadata['cj_vid'] ?? '') === $row["cj_variant_{$n}"]);
            if (! $variant) {
                return null;
            }
            $targets[] = ['target_type' => 'product', 'target_id' => $variant->product_id, 'product_variant_id' => $variant->id];
        }

        return $targets;
    }
}
