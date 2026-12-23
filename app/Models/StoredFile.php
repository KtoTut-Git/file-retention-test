<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

#[Fillable(['uuid', 'original_name', 'extension', 'mime_type', 'size', 'expires_at'])]
class StoredFile extends Model
{
    public const DIRECTORY = 'uploads';
    public const TTL_HOURS = 24;

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'expires_at' => 'datetime',
        ];
    }

    /** Files are stored under their UUID only, so the path never depends on user input. */
    public static function pathFor(string $uuid): string
    {
        return self::DIRECTORY.'/'.$uuid;
    }

    public function path(): string
    {
        return self::pathFor($this->uuid);
    }

    public function humanSize(): string
    {
        return $this->size >= 1048576
            ? round($this->size / 1048576, 1).' MB'
            : max(1, (int) ceil($this->size / 1024)).' KB';
    }

    /** Original name reduced to a safe "name.ext" for display and Content-Disposition. */
    public function safeName(): string
    {
        $base = Str::of(pathinfo($this->original_name, PATHINFO_FILENAME))
            ->ascii()
            ->replaceMatches('/[^A-Za-z0-9._ -]+/', '_')
            ->trim(' ._-')
            ->limit(150, '');

        return ($base->isEmpty() ? 'file' : (string) $base).'.'.$this->extension;
    }
}
