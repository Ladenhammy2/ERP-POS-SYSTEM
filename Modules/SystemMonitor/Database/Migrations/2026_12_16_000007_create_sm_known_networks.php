<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\SystemMonitor\Support\NetworkKey;

return new class extends Migration
{
    public function up(): void
    {
        // Every network a user has signed in from (IPv4 /16, IPv6 /48 by
        // default). sm_known_devices only remembers a device's LAST IP, so
        // a phone alternating Wi-Fi and mobile data looked "new" on every
        // switch; "new location" is now judged against this full history.
        Schema::create('sm_known_networks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('network', 64);           // "41.90.0.0/16"
            $table->string('last_ip', 45)->nullable();
            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['user_id', 'network']);
        });

        // Backfill from what device trust already knows, so existing users
        // don't get a "new network" alert on their first login after deploy.
        $now = now();
        DB::table('sm_known_devices')->whereNotNull('ip_address')
            ->orderBy('id')
            ->chunk(500, function ($rows) use ($now) {
                $insert = [];
                foreach ($rows as $row) {
                    $network = NetworkKey::for($row->ip_address);
                    if ($network === null) {
                        continue;
                    }
                    $insert[$row->user_id.'|'.$network] = [
                        'user_id' => $row->user_id,
                        'network' => $network,
                        'last_ip' => $row->ip_address,
                        'first_seen_at' => $row->first_seen_at ?? $now,
                        'last_seen_at' => $row->last_seen_at ?? $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
                if ($insert) {
                    DB::table('sm_known_networks')->insertOrIgnore(array_values($insert));
                }
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('sm_known_networks');
    }
};
