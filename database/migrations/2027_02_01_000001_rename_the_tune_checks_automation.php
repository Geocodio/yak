<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The built-in row copied its name and prompt when it was made. A row that still holds the old defaults takes the new ones;
 * words a team changed stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        $automations = fn () => DB::table('automations')->where('built_in', 'tune-pr-reviews');

        $automations()->where('name', 'Tune PR reviews')->update(['name' => 'Tune Yak checks']);
        $automations()
            ->where('prompt', "Read the last four weeks of ratings, won't-fix answers, withdrawn findings and the issues that a review missed. Suggest changes to the review prompts, the deep review settings and the path filters, with the evidence for each.")
            ->update(['prompt' => "Read the last four weeks of ratings, won't-fix answers, withdrawn findings and the issues that a check missed. Suggest changes to the check prompts, the deep check settings and the path filters, with the evidence for each."]);
    }
};
