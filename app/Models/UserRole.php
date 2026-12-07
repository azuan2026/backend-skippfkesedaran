<?php

namespace App\Models;

use App\Enums\Role;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $user_id
 * @property Role $role
 */
class UserRole extends Model
{
    public $incrementing = false;

    public const UPDATED_AT = null;

    protected $primaryKey = 'role';

    protected $fillable = ['user_id', 'role'];

    protected function casts(): array
    {
        return ['role' => Role::class];
    }
}
