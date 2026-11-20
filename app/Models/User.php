<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Database\Eloquent\SoftDeletes;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, SoftDeletes;
   public const STATUS_MODES = ['online', 'away', 'offline', 'dnd'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
      
        'name',
        'email',
        // 'profile_picture_path',
        'password',
        'email_verified_at',
        'ip_address',
        'user_agent',
        'role',
        'password_changed_at',
        'remembertoken',
        'last_activity',
    ];

    protected $hidden = [
        'password',
        'remembertoken',
    ];

   

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'password_changed_at' => 'datetime',
        
        ];
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    
//    public function companies()
// {
//     return $this->belongsToMany(Company::class, null, 'user_ids', 'company_ids');
// }

// public function roles()
// {
//     return $this->hasMany(UserRoles::class, 'user_id');
// }

// public function createdCompany()
//     {
       
//         return $this->hasOne(Company::class, 'creator_id', '_id');
        
       
//     }

}
