<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BranchMigration extends Model
{
    use HasUuids;

    protected $fillable = [
        'organization_id',
        'branch_id',
        'file_name',
        'file_path',
        'status',
        'total_rows',
        'matched_exact_count',
        'matched_similarity_count',
        'collision_count',
        'new_product_count',
        'processed_count',
        'error_message',
        'mapping_config',
        'created_by',
    ];

    protected $casts = [
        'mapping_config' => 'array',
        'total_rows' => 'integer',
        'matched_exact_count' => 'integer',
        'matched_similarity_count' => 'integer',
        'collision_count' => 'integer',
        'new_product_count' => 'integer',
        'processed_count' => 'integer',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class)->withoutGlobalScope('non_legacy');
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BranchMigrationItem::class);
    }

    public static function bucketSqlExpressions(): array
    {
        $skip = "(user_action = 'SKIP' OR (user_action = 'AUTO' AND suggested_action = 'SKIP'))";
        $active = "(user_action != 'SKIP' AND NOT (user_action = 'AUTO' AND suggested_action = 'SKIP'))";

        return [
            'skip' => $skip,
            'active' => $active,
            'same' => "({$active} AND ((is_reviewed = 1 AND user_action IN ('MERGE_AS_ALIAS', 'UPDATE_STOCK')) OR (is_reviewed = 0 AND match_type IN ('EXACT_BARCODE', 'EXACT_NAME'))))",
            'similarity_pending' => "({$active} AND is_reviewed = 0 AND match_type = 'SIMILARITY')",
            'collision_pending' => "({$active} AND is_reviewed = 0 AND match_type = 'COLLISION')",
            'new_or_diff' => "({$active} AND ((is_reviewed = 1 AND user_action = 'CREATE_NEW') OR (is_reviewed = 0 AND match_type = 'NEW_PRODUCT')))",
            'reviewed' => "(is_reviewed = 1)",
        ];
    }

    public function getBucketCounts(): object
    {
        $sql = static::bucketSqlExpressions();

        return $this->items()
            ->selectRaw("
                count(*) as total,
                count(case when {$sql['same']} then 1 end) as same_count,
                count(case when {$sql['similarity_pending']} then 1 end) as similarity_pending_count,
                count(case when {$sql['collision_pending']} then 1 end) as collision_pending_count,
                count(case when {$sql['new_or_diff']} then 1 end) as new_or_diff_count,
                count(case when {$sql['skip']} then 1 end) as skipped_count,
                count(case when {$sql['reviewed']} then 1 end) as reviewed_count,
                count(case when is_executed = 1 then 1 end) as processed_count
            ")
            ->first();
    }

    public function updateCounters(): void
    {
        $counts = $this->getBucketCounts();

        if ($counts) {
            $this->updateQuietly([
                'total_rows' => (int) $counts->total,
                'matched_exact_count' => (int) $counts->same_count,
                'matched_similarity_count' => (int) $counts->similarity_pending_count,
                'collision_count' => (int) $counts->collision_pending_count,
                'new_product_count' => (int) $counts->new_or_diff_count,
                'processed_count' => (int) $counts->processed_count,
            ]);
        }
    }
}
