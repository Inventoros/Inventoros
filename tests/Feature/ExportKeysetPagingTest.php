<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domains\Reporting\Exports\ExportFactory;
use App\Domains\Reporting\Exports\KeysetPager;
use App\Domains\Reporting\Exports\StreamingXlsxWriter;
use App\Models\Auth\Organization;
use App\Models\Order\Order;
use App\Models\Order\OrderItem;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithMapping;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Api\Concerns\BuildsApiFixtures;
use Tests\TestCase;

/**
 * The streaming writer continues each page after the last row it read, so
 * rows added or deleted while an export runs cannot make it repeat or miss
 * another row, as LIMIT/OFFSET pages would.
 */
class ExportKeysetPagingTest extends TestCase
{
    use BuildsApiFixtures, RefreshDatabase;

    private const PAGE = 3;

    private int $organizationId;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['excel.exports.chunk_size' => self::PAGE]);
        $this->markInstalled();
        $this->organizationId = $this->makeOrganization()->id;
    }

    /** @return array<string, array{0: string}> */
    public static function types(): array
    {
        return ['products' => ['products'], 'orders' => ['orders'], 'order lines' => ['order_lines'], 'users' => ['users']];
    }

    #[DataProvider('types')]
    public function test_the_rows_come_in_the_export_order(string $type): void
    {
        $this->seedRows($type);

        $this->assertSame($this->ids($type), $this->export($type));
    }

    #[DataProvider('types')]
    public function test_rows_added_during_an_export_repeat_nothing(string $type): void
    {
        $this->seedRows($type);
        $before = $this->ids($type);

        $read = $this->export($type, function (int $mapped) use ($type): void {
            if ($mapped % self::PAGE === 1) {
                // One that sorts before everything read, one among what is left.
                $this->insert($type, '2026-02-01 00:00:00');
                $this->insert($type, '2026-01-01 00:00:00');
            }
        });

        $this->assertSame(array_unique($read), $read, 'A row was exported twice.');
        $this->assertSame($before, array_values(array_intersect($read, $before)));
    }

    #[DataProvider('types')]
    public function test_rows_deleted_during_an_export_drop_no_other_row(string $type): void
    {
        $this->seedRows($type);
        $before = $this->ids($type);

        // Two rows already read, the last of them the one the next page
        // continues after.
        $read = $this->export($type, function (int $mapped, array $read) use ($type): void {
            if ($mapped === self::PAGE) {
                DB::table($type === 'order_lines' ? 'order_items' : $type)->whereIn('id', [$read[0], $read[self::PAGE - 1]])->delete();
            }
        });

        $this->assertSame($before, $read);
    }

    public function test_lines_of_orders_without_a_creation_time_are_each_exported_once(): void
    {
        $this->seedRows('order_lines');
        foreach (Order::query()->orderBy('id')->pluck('id')->take(4) as $id) {
            DB::table('orders')->where('id', $id)->update(['created_at' => null]);
        }

        $this->assertSame($this->ids('order_lines'), $this->export('order_lines'));
    }

    /** @return array<string, array{0: int}> */
    public static function unusablePageSizes(): array
    {
        return ['zero' => [0], 'negative' => [-5]];
    }

    #[DataProvider('unusablePageSizes')]
    public function test_a_page_size_below_one_reads_every_row_in_default_pages(int $size): void
    {
        $this->seedRows('orders');
        $queries = 0;
        // A page size that reads nothing must fail the test, not loop for ever.
        DB::listen(function () use (&$queries): void {
            if (++$queries > 50) {
                throw new LogicException('The pager does not end.');
            }
        });

        $query = ExportFactory::make('orders', $this->organizationId)->query();
        $ids = array_map(fn ($order) => $order->getKey(), iterator_to_array(KeysetPager::rows($query, $size), false));

        $this->assertSame($this->ids('orders'), $ids);
    }

    public function test_an_order_that_cannot_be_paged_by_key_is_refused(): void
    {
        $export = new class implements FromQuery
        {
            public function query(): Builder
            {
                return Order::query()->orderBy('created_at');
            }
        };

        $this->expectException(LogicException::class);

        app(StreamingXlsxWriter::class)->store($export, 'exports/out.xlsx', 'local');
    }

    /**
     * Seven rows (two and a bit pages), several created at the same moment.
     */
    private function seedRows(string $type): void
    {
        foreach (['01', '01', '01', '01', '02', '03', '03'] as $day) {
            $this->insert($type, "2026-01-{$day} 00:00:00");
        }
    }

    private function insert(string $type, string $createdAt): void
    {
        $n = ++$this->sequence;
        $organization = DB::table('organizations')->find($this->organizationId);

        if ($type === 'products') {
            $id = $this->makeProduct(Organization::find($organization->id), ['sku' => "KEY-{$n}"])->id;
            DB::table('products')->where('id', $id)->update(['created_at' => $createdAt]);
        } elseif ($type === 'users') {
            $id = $this->makeMember(Organization::find($organization->id))->id;
            DB::table('users')->where('id', $id)->update(['created_at' => $createdAt]);
        } else {
            $order = Order::create([
                'organization_id' => $organization->id, 'order_number' => "KEY-{$n}", 'status' => 'pending',
                'subtotal' => 1, 'tax' => 0, 'total' => 1, 'currency' => 'USD', 'order_date' => $createdAt,
            ]);
            DB::table('orders')->where('id', $order->id)->update(['created_at' => $createdAt]);

            if ($type === 'order_lines') {
                foreach ([1, 2] as $line) {
                    OrderItem::create([
                        'order_id' => $order->id, 'product_name' => "Line {$line}", 'quantity' => 1,
                        'unit_price' => 1, 'subtotal' => 1, 'tax' => 0, 'total' => 1,
                    ]);
                }
            }
        }
    }

    /**
     * The ids the export's own query returns, read in one go.
     *
     * @return array<int, int>
     */
    private function ids(string $type): array
    {
        return ExportFactory::make($type, $this->organizationId)->query()->get()->modelKeys();
    }

    /**
     * Run the export through the writer and return the ids it mapped, calling
     * $during after each row with how many there are and which.
     *
     * @param  (Closure(int, array<int, int>): void)|null  $during
     * @return array<int, int>
     */
    private function export(string $type, ?Closure $during = null): array
    {
        $export = new class(ExportFactory::make($type, $this->organizationId), $during) implements FromQuery, WithMapping
        {
            /** @var array<int, int> */
            public array $read = [];

            public function __construct(private readonly FromQuery $export, private readonly ?Closure $during) {}

            public function query(): Builder
            {
                return $this->export->query();
            }

            public function map($row): array
            {
                $mapped = $this->export->map($row);
                $this->read[] = $row->getKey();
                // A broken paging must fail the test, not run for ever.
                if (count($this->read) > 100) {
                    throw new LogicException('The export does not end.');
                }
                if ($this->during !== null) {
                    ($this->during)(count($this->read), $this->read);
                }

                return $mapped;
            }
        };

        app(StreamingXlsxWriter::class)->store($export, 'exports/out.xlsx', 'local');

        return $export->read;
    }
}
