<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Rename the seeded agricultural doctor feature and add-on to plant protection engineer
 * on existing installations without overwriting custom admin-edited names.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('features', 'modules.agri_doctor', ['en' => 'Agricultural doctor', 'ar' => 'الطبيب الزراعي'], ['en' => 'Plant protection engineer', 'ar' => 'المهندس الوقائي']);
        $this->rename('addons', 'agri_doctor', ['en' => 'Agricultural Doctor', 'ar' => 'الطبيب الزراعي'], ['en' => 'Plant Protection Engineer', 'ar' => 'المهندس الوقائي']);
    }

    public function down(): void
    {
        $this->rename('features', 'modules.agri_doctor', ['en' => 'Plant protection engineer', 'ar' => 'المهندس الوقائي'], ['en' => 'Agricultural doctor', 'ar' => 'الطبيب الزراعي']);
        $this->rename('addons', 'agri_doctor', ['en' => 'Plant Protection Engineer', 'ar' => 'المهندس الوقائي'], ['en' => 'Agricultural Doctor', 'ar' => 'الطبيب الزراعي']);
    }

    /**
     * @param  array<string, string>  $from
     * @param  array<string, string>  $to
     */
    private function rename(string $table, string $code, array $from, array $to): void
    {
        $row = DB::table($table)->where('code', $code)->first(['id', 'name']);
        if (! $row) {
            return;
        }
        $name = json_decode((string) $row->name, true) ?? [];
        $changed = false;
        foreach ($from as $locale => $old) {
            if (($name[$locale] ?? null) === $old) {
                $name[$locale] = $to[$locale];
                $changed = true;
            }
        }
        if ($changed) {
            DB::table($table)->where('id', $row->id)->update(['name' => json_encode($name, JSON_UNESCAPED_UNICODE)]);
        }
    }
};
