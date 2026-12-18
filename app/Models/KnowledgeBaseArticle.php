<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class KnowledgeBaseArticle extends Model
{
    use SoftDeletes;

    protected $table = 'kb_articles';
    
    protected $fillable = [
        'kb_category_id',
        'created_by',
        'updated_by',
        'title',
        'slug',
        'type',
        'audience',
        'status',
        'body',
        'excerpt',
        'video_url',
        'external_url',
        'document_path',
        'document_original_name',
        'document_mime_type',
        'document_size',
        'sort_order',
        'published_at',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'views_owner' => 'integer',
        'views_affiliate' => 'integer',
        'views_finance_partner' => 'integer',
        'published_at' => 'datetime',
        'document_size' => 'integer',
    ];

    protected static function boot()
    {
        parent::boot();
        
        static::creating(function ($article) {
            if (empty($article->slug)) {
                $article->slug = Str::slug($article->title);
            }
            
            if ($article->status === 'published' && empty($article->published_at)) {
                $article->published_at = now();
            }
        });

        static::updating(function ($article) {
            if ($article->isDirty('status') && $article->status === 'published' && empty($article->published_at)) {
                $article->published_at = now();
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(KnowledgeBaseCategory::class, 'kb_category_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function views(): HasMany
    {
        return $this->hasMany(KnowledgeBaseArticleView::class, 'kb_article_id');
    }

    /**
     * Articles that explain a feature still switched OFF — [slug => the setting that switches it on].
     * They ship with the feature but stay invisible everywhere (lists, search, direct link) until the
     * switch flips, so the KB never teaches something an affiliate can't use yet.
     */
    public const FEATURE_GATES = [
        'af-team-program' => 'TEAM_PROGRAM_ENABLED',
    ];

    /** Slugs whose feature is currently off. */
    public static function featureGatedSlugs(): array
    {
        return array_keys(array_filter(self::FEATURE_GATES, fn ($option) => (int) getOption($option, 0) !== 1));
    }

    /** Published AND not waiting on a switched-off feature. */
    public function isVisible(): bool
    {
        return $this->status === 'published' && ! in_array($this->slug, self::featureGatedSlugs(), true);
    }

    public function scopePublished($query)
    {
        return $query->where('status', 'published')->whereNotIn('slug', self::featureGatedSlugs());
    }

    public function scopeForAudience($query, string $audience)
    {
        return $query->where(function ($q) use ($audience) {
            $q->where('audience', $audience)
              ->orWhere('audience', 'both');
        });
    }

    public function getAudienceLabelAttribute(): string
    {
        return match($this->audience) {
            'owners' => 'Owners Only',
            'affiliates' => 'Affiliates Only',
            'finance_partners' => 'Finance Partners Only',
            'both' => 'Everyone',
            default => 'Unknown',
        };
    }

    public function getTypeLabelAttribute(): string
    {
        return match($this->type) {
            'article' => 'Article',
            'video' => 'Video',
            'document' => 'Document',
            'link' => 'External Link',
            default => 'Unknown',
        };
    }

    public function getStatusColorAttribute(): string
    {
        return match($this->status) {
            'published' => 'green',
            'draft' => 'amber',
            'archived' => 'grey',
            default => 'grey',
        };
    }

    public function incrementViews(string $viewerType): void
    {
        match ($viewerType) {
            'owner' => $this->increment('views_owner'),
            'finance_partner' => $this->increment('views_finance_partner'),
            default => $this->increment('views_affiliate'),
        };
    }
}