<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Reviews posted before `pr_review_findings` existed have only their inline comments. Each such comment becomes an
 * inline finding row, so the thread page counts the open ones; reviews that already have finding rows are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        $findings = DB::table('pr_review_comments')
            ->join('pr_reviews', 'pr_reviews.id', '=', 'pr_review_comments.pr_review_id')
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('pr_review_findings')->whereColumn('pr_review_findings.pr_review_id', 'pr_reviews.id'))
            ->selectRaw(implode(', ', [
                'pr_reviews.id',
                'pr_review_comments.id',
                'pr_reviews.repo',
                'pr_reviews.pr_number',
                'pr_reviews.pr_url',
                '(select count(*) from pr_reviews as earlier where earlier.pr_url = pr_reviews.pr_url and earlier.id <= pr_reviews.id)',
                'pr_reviews.review_scope',
                "case when pr_review_comments.proof_status is null then 'fast' else 'deep' end",
                'pr_review_comments.file_path',
                'pr_review_comments.line_number',
                'pr_review_comments.severity',
                'pr_review_comments.category',
                'pr_review_comments.body',
                'pr_review_comments.is_suggestion',
                "'inline'",
                'pr_review_comments.resolution_status',
                'pr_review_comments.proof_status',
                'pr_review_comments.created_at',
                'pr_review_comments.updated_at',
            ]));

        DB::table('pr_review_findings')->insertUsing([
            'pr_review_id', 'pr_review_comment_id', 'repo', 'pr_number', 'pr_url', 'round', 'review_scope', 'source',
            'file_path', 'line_number', 'severity', 'category', 'body', 'is_suggestion', 'placement',
            'resolution_status', 'proof_status', 'created_at', 'updated_at',
        ], $findings);
    }
};
