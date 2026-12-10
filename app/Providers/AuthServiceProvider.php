<?php

namespace App\Providers;

use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        \App\Models\CompanyInformation::class => \App\Policies\CompanyPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     *
     * @return void
     */
    public function boot()
    {
        $this->registerPolicies();
    }

    public function register()
    {
        // Apply module restrictions before package permission grants are registered.
        $this->app->booting(function () {
            Gate::before(function ($user, $ability) {
                if ($ability === 'vendor-evaluation.view') {
                    return $user->isPurchasing();
                }
                if (in_array($ability, ['vendor-evaluation.create', 'vendor-evaluation-template.manage'], true)) {
                    return $user->isPurchasing() && $user->hasRole('super-user');
                }
                return null;
            });
        });
    }
}
