<?php

use Carbon\CarbonImmutable;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $zone = config('app.timezone');
        DB::table('orders')->whereNotNull('raw_payload')->chunkById(250, function ($orders) use ($zone): void {
            foreach ($orders as $order) {
                $payload = json_decode($order->raw_payload, true);
                foreach (['order_created_at' => 'create_time', 'order_paid_at' => 'pay_time'] as $column => $field) {
                    $epoch = filter_var($payload[$field] ?? null, FILTER_VALIDATE_INT);
                    if (! $epoch || $epoch < 0) {
                        continue;
                    }

                    $utc = CarbonImmutable::createFromTimestampUTC($epoch);
                    $old = $utc->toDateTimeString();
                    $correct = $utc->setTimezone($zone)->toDateTimeString();
                    if ($old === $order->$column && $old !== $correct) {
                        DB::table('orders')->where('id', $order->id)->where($column, $old)
                            ->update([$column => $correct]);
                    }
                }
            }
        });
    }

    public function down(): void
    {
        // A rollback of the application must preserve corrected historical dates.
    }
};
