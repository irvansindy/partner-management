<?php

namespace App\Models;

use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Spatie\Permission\Models\Role;

class User extends Authenticatable implements MustVerifyEmail
{
    use HasApiTokens, HasFactory, Notifiable, HasRoles;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $guarded = [];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
    ];

    public function adminlte_image()
    {
        return $this->avatar_url;
    }

    public function getAvatarUrlAttribute(): string
    {
        return $this->avatar_path
            ? route('profile.photo', ['v' => sha1($this->avatar_path)])
            : asset('assets/images/avatars/avatar1.png');
    }
    public function adminlte_desc()
    {
        return 'That\'s a nice guy';
    }
    public function adminlte_profile_url()
    {
        // return 'profile/username';
        return 'profile';
    }
    public function office()
    {
        return $this->hasOne(MasterOffice::class, 'id', 'office_id');
    }
    public function division()
    {
        return $this->belongsTo(MasterDivision::class, 'division_id');
    }
    public function dept()
    {
        return $this->hasOne(MasterDepartment::class, 'id', 'department_id');
    }

    public function isFatFinanceApprover(): bool
    {
        $divisionName = trim((string) optional($this->division)->name);
        $departmentName = trim((string) optional($this->dept)->name);

        return strcasecmp($divisionName, 'FAT') === 0
            && strcasecmp($departmentName, 'Finance') === 0;
    }

    public function isPurchasing(): bool
    {
        return strcasecmp(trim((string) optional($this->division)->name), 'Purchasing') === 0
            || strcasecmp(trim((string) optional($this->dept)->name), 'Purchasing') === 0;
    }
    public function jobTitle()
    {
        return $this->belongsTo(MasterJobTitles::class, 'job_title_id');
    }
    public function level()
    {
        return $this->hasOneThrough(
            MasterLevelJobs::class,
            MasterJobTitles::class,
            'id',          // Foreign key di MasterJobTitles
            'id',          // Foreign key di MasterLevelJobs
            'job_title_id',// Local key di Users
            'level_id'     // Local key di MasterJobTitles
        );
    }
    public function parent()
    {
        return $this->hasMany(User::class, 'parent_user_id');
    }
    public function companyInformation()
    {
        // return $this->hasOne(CompanyInformation::class);
        return $this->hasMany(CompanyInformation::class);
    }
    // helper untuk company type customer
    public function customerCompany()
    {
        return $this->hasOne(\App\Models\CompanyInformation::class)->where('type', 'customer');
    }

    // helper untuk company type vendor
    public function vendorCompany()
    {
        return $this->hasOne(\App\Models\CompanyInformation::class)->where('type', 'vendor');
    }
}
