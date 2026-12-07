<?php

namespace App\Console\Commands;

use App\Models\Course;
use App\Support\ProgramSlug;
use Illuminate\Console\Command;

/**
 * Optional, run by hand: give EXISTING programs with an Arabic title their readable Arabic slug (`altsoyk-alrkmy` → `التسويق-الرقمي`).
 * The old slug is kept as an alias by the Course model, so every link already sent keeps working. English titles are never touched,
 * and a course whose slug is already its title slug (or a `-N` form of it) is skipped. Not run by any migration.
 *
 *   php artisan programs:canonical-slugs --dry-run          what would change (id | old | new), nothing written
 *   php artisan programs:canonical-slugs --course=12 --course=40
 *   php artisan programs:canonical-slugs
 */
class ProgramCanonicalSlugsCommand extends Command
{
    protected $signature = 'programs:canonical-slugs {--dry-run : Show what would change without writing} {--course=* : Only these course ids}';

    protected $description = 'Give programs with an Arabic title a readable Arabic slug (old slugs stay as aliases)';

    public function handle(): int
    {
        $dry  = (bool) $this->option('dry-run');
        $only = collect((array) $this->option('course'))->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->values();

        $rows = [];
        Course::query()
            ->when($only->isNotEmpty(), fn ($q) => $q->whereIn('id', $only->all()))
            ->orderBy('id')
            ->select(['id', 'title', 'slug'])
            ->chunkById(200, function ($courses) use (&$rows, $dry) {
                foreach ($courses as $course) {
                    $title = (string) $course->title;
                    if (! ProgramSlug::hasArabic($title)) {
                        continue;
                    }
                    $base = ProgramSlug::fromTitle($title);
                    if ($base === '' || self::isFormOf((string) $course->slug, $base)) {
                        continue;
                    }

                    $new = ProgramSlug::unique($base, (int) $course->id);
                    $rows[] = [$course->id, (string) $course->slug, $new];

                    if (! $dry) {
                        // a full model save, so the Course hook keeps the old slug as an alias
                        $fresh = Course::query()->find($course->id);
                        $fresh?->forceFill(['slug' => $new])->save();
                    }
                }
            });

        if ($rows === []) {
            $this->info('Nothing to change.');

            return self::SUCCESS;
        }

        $this->table(['id', 'old', 'new'], $rows);
        $this->info($dry
            ? count($rows).' program(s) would change (dry run, nothing written).'
            : count($rows).' program(s) changed; the old slugs are kept as aliases.');

        return self::SUCCESS;
    }

    /** Whether the slug is already the title slug or one of its `-N` forms. */
    private static function isFormOf(string $slug, string $base): bool
    {
        return $slug === $base || preg_match('/^'.preg_quote($base, '/').'-\d+$/u', $slug) === 1;
    }
}
