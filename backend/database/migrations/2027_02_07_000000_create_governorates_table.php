<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Governorates get their own records (admin CRUD). cities.state stays as a copy of the governorate's name, so everything that reads it is unchanged. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('governorates', function (Blueprint $t) {
            $t->id();
            $t->json('name');
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::table('cities', function (Blueprint $t) {
            $t->foreignId('governorate_id')->nullable()->after('country_id')->constrained()->nullOnDelete();
        });

        $cities = DB::table('cities')->whereNotNull('state')->orderBy('sort_order')->orderBy('id')->get(['id', 'state', 'is_active', 'deleted_at'])
            ->filter(fn ($c) => array_filter((array) json_decode($c->state, true)));
        foreach ($cities->groupBy('state') as $name => $own) {
            $id = DB::table('governorates')->insertGetId(['name' => $name, 'is_active' => $own->contains(fn ($c) => $c->is_active && ! $c->deleted_at), 'created_at' => now(), 'updated_at' => now()]);
            DB::table('cities')->whereIn('id', $own->pluck('id'))->update(['governorate_id' => $id]);
        }
    }

    public function down(): void
    {
        Schema::table('cities', fn (Blueprint $t) => $t->dropConstrainedForeignId('governorate_id'));
        Schema::dropIfExists('governorates');
    }
};
