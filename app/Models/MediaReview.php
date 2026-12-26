<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MediaReview extends Model
{
    protected $fillable = ['media_id', 'user_id', 'rating', 'review', 'takeaway'];

    /**
     * Übersetzt 1–5 Sterne in das Urteil des Daumens: 1 = gut, 0 = schlecht.
     *
     * Der Daumen bei der Rückgabe steht als 0/1 an der Ausleihe (Loan), die
     * Sterne stehen hier. Die beiden Skalen dürfen nie direkt verglichen
     * werden – eine 1 ist dort das beste, hier das schlechteste Urteil.
     */
    public static function urteil(?int $sterne): ?int
    {
        return match (true) {
            $sterne === null, $sterne === 3 => null,
            $sterne > 3                     => 1,
            default                         => 0,
        };
    }

    public function media(): BelongsTo  { return $this->belongsTo(Media::class); }
    public function user(): BelongsTo   { return $this->belongsTo(User::class); }
}
