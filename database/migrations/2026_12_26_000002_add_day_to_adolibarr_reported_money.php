<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The day Dolibarr shows for a reported payment or credit note, and the time zone Dolibarr worked in. Old rows stay
 * empty until the invoice is read again; the zone stays empty while the connection names none.
 */
return new class extends Migration {
    private const COLUMNS = ['occurred_on' => 10, 'day_zone' => 64, 'day_zone_from' => 8];

    public function up(): void
    {
        foreach (self::COLUMNS as $column => $length) {
            if (Schema::hasTable('adolibarr_reported_money') && !Schema::hasColumn('adolibarr_reported_money', $column)) {
                Schema::table('adolibarr_reported_money', static function (Blueprint $table) use ($column, $length) {
                    $table->string($column, $length)->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $column) {
            if (Schema::hasColumn('adolibarr_reported_money', $column)) {
                Schema::table('adolibarr_reported_money', static function (Blueprint $table) use ($column) {
                    $table->dropColumn($column);
                });
            }
        }
    }
};
