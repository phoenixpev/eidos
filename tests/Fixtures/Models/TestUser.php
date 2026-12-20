<?php

declare(strict_types=1);

namespace Eidos\Forms\Tests\Fixtures\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;

final class TestUser extends Authenticatable
{
    protected $table = 'test_users';

    protected $guarded = [];

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }
}
