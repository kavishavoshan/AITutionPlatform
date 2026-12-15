<?php

namespace App\Models;

use App\Modules\Tenant\Concerns\BelongsToTenant;
use App\Support\SecretValue;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * A tenant's AI provider credential. The secret is encrypted at rest with
 * Laravel's encrypter (encrypted cast) and hidden from serialization; read
 * it only through secret(), which wraps it in a SecretValue.
 */
class TenantAiCredential extends Model
{
    use BelongsToTenant;
    use HasUlids;

    public const ACTIVE = 'active';

    public const REVOKED = 'revoked';

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $hidden = ['encrypted_secret'];

    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    protected function casts(): array
    {
        return [
            'encrypted_secret' => 'encrypted',
            'revoked_at' => 'immutable_datetime',
        ];
    }

    public function secret(): SecretValue
    {
        return new SecretValue((string) $this->encrypted_secret);
    }
}
