<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/** php artisan ai-draft:estimate-cost 12000 3400 [--count=1]: trial cost from the tokens the draft responses / logs report. */
class AiDraftEstimateCostCommand extends Command
{
    protected $signature = 'ai-draft:estimate-cost {input : total input tokens} {output : total output tokens} {--count=1 : number of drafts, to show the average}';

    protected $description = 'Estimate the USD cost of AI drafts from token counts, using the configured per-million-token prices';

    public function handle(): int
    {
        $in = max(0, (int) $this->argument('input'));
        $out = max(0, (int) $this->argument('output'));
        $count = max(1, (int) $this->option('count'));
        $pIn = (float) config('ai_draft.prices.input_per_mtok');
        $pOut = (float) config('ai_draft.prices.output_per_mtok');

        $total = $in / 1_000_000 * $pIn + $out / 1_000_000 * $pOut;

        $this->line(sprintf('input  %d tokens x $%s/MTok = $%.6f', $in, rtrim(rtrim(number_format($pIn, 4), '0'), '.'), $in / 1_000_000 * $pIn));
        $this->line(sprintf('output %d tokens x $%s/MTok = $%.6f', $out, rtrim(rtrim(number_format($pOut, 4), '0'), '.'), $out / 1_000_000 * $pOut));
        $this->info(sprintf('total  $%.6f for %d draft(s), about $%.6f each', $total, $count, $total / $count));

        return self::SUCCESS;
    }
}
