<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_admin')->default(false)->after('password');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->uuid('public_id')->nullable()->after('id');
        });

        // Backfill existing orders so their customer status pages keep working.
        DB::table('orders')->whereNull('public_id')->orderBy('id')->each(function ($order) {
            DB::table('orders')->where('id', $order->id)->update(['public_id' => (string) Str::uuid()]);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->unique('public_id');
        });

        // Existing accounts were all created as admins before roles existed.
        DB::table('users')->update(['is_admin' => true]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['public_id']);
            $table->dropColumn('public_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_admin');
        });
    }
};
