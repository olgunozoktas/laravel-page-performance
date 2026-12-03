<?php

declare(strict_types=1);

namespace Olgun\PagePerformance\Benchmark\Cases;

use Olgun\PagePerformance\Audit\PhpCodeRules;
use Olgun\PagePerformance\Benchmark\AbstractBenchmarkCase;

/**
 * Benchmarks token-verified plain PHP static auditing across controllers,
 * models, and queued jobs.
 */
final class PhpCodeRulesCase extends AbstractBenchmarkCase
{
    private string $sampleSource = '';

    public function id(): string
    {
        return 'audit.php-code-rules';
    }

    public function suite(): string
    {
        return 'audit';
    }

    public function label(): string
    {
        return 'Plain PHP token static audit (controllers/models/jobs)';
    }

    public function defaultIterations(): int
    {
        return 500;
    }

    public function prepare(int $iterations): void
    {
        $this->sampleSource = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class OrderController
{
    public function index(array $ids): array
    {
        $users = User::all();
        $total = Order::where('paid', true)->get()->count();
        $key = env('APP_KEY');
        $out = [];

        foreach ($ids as $id) {
            $order = Order::find($id);
            $meta = Cache::get('order.'.$id);
            $resp = Http::get('https://api.example.test/orders/'.$id);
            $order?->save();
            $out[] = [$order, $meta, $resp];
        }

        return ['users' => $users, 'total' => $total, 'key' => $key, 'out' => $out];
    }
}
PHP;
    }

    public function runOnce(int $iterations): string
    {
        $count = 0;

        for ($i = 0; $i < $iterations; $i++) {
            $count = count(PhpCodeRules::scan('app/Http/Controllers/OrderController.php', $this->sampleSource));
        }

        return 'findings='.$count;
    }
}
