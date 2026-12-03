<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The guide (section 11) leaves "show amounts before final approval?" to
 * IT + management. Default here: hidden. Flip it from the Settings module.
 * `my_incentives` lets the app show/hide the feature, like the other my_* flags.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('settings')->insertOrIgnore([
            [
                'key' => 'incentives_show_unapproved',
                'value' => 'false',
                'type' => 'boolean',
                'description' => 'When true, the app shows the expected incentive (incentiveSar) before final approval. When false, only the approved amount (final/paid) is shown.',
                'is_public' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'key' => 'my_incentives',
                'value' => 'true',
                'type' => 'boolean',
                'description' => 'Enables the "My Incentives" feature in the app.',
                'is_public' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);
    }

    public function down(): void
    {
        DB::table('settings')->whereIn('key', ['incentives_show_unapproved', 'my_incentives'])->delete();
    }
};
