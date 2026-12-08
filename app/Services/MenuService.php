<?php
namespace App\Services;

use App\Models\Menu;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class MenuService
{
    public function getAccessibleMenus()
    {
        $user = Auth::user();

        $menus = Menu::where('is_active', true)
            ->orderBy('order')
            ->get()
            ->filter(function ($menu) use ($user) {
                return !$menu->can_permission || $user->can($menu->can_permission);
            });

        $tree = $this->buildMenuTree($menus);

        if ($user && $user->hasRole('super-admin')) {
            $tree->push([
                'id' => 'observability',
                'name' => __('observability.menu'),
                'url' => route('admin.observability.index'),
                'icon' => 'fas fa-chart-line',
                'parent_id' => null,
                'order' => PHP_INT_MAX - 1,
                'children' => collect(),
            ]);
        }

        if ($user->can("vendor-evaluation-template.manage")) {
            $tree->push(["id" => "vendor-rubrics", "name" => __("rubric.title"), "url" => route("rubrics.index"), "icon" => "fas fa-list", "parent_id" => null, "order" => PHP_INT_MAX, "children" => collect()]);
        }

        if ($user->hasRole('super-admin')
            || $user->can('vendor-evaluation.create')
            || $user->can('vendor-evaluation-template.manage')
            || DB::table('vendor_evaluation_reviews')->where('user_id', $user->id)->exists()) {
            $tree->push(["id" => "vendor-evaluations", "name" => __("rubric.forms"), "url" => route("evaluations.index"), "icon" => "fas fa-clipboard-list", "parent_id" => null, "order" => PHP_INT_MAX, "children" => collect()]);
        }

        return $tree;
    }

    private function buildMenuTree($menus, $parentId = null)
    {
        return $menus->filter(function ($menu) use ($parentId) {
            return $menu->parent_id == $parentId;
        })->map(function ($menu) use ($menus) {
            $url = $menu->url_name;
            if ($url === '#' || $url === '') {
                $url = null;
            }

            return [
                'id' => $menu->id,
                'name' => $menu->name_text,
                'url' => $url,
                'icon' => $menu->icon,
                'parent_id' => $menu->parent_id,
                'order' => $menu->order,
                'children' => $this->buildMenuTree($menus, $menu->id)->values()
            ];

        })->values();
    }
}
