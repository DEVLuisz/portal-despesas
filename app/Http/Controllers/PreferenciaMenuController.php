<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Troca o menu entre horizontal e vertical (atalho no menu do usuário) e volta para a mesma página. */
class PreferenciaMenuController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $menu = $request->input('menu');
        $user = $request->user();
        $user->forceFill(['menu' => array_key_exists($menu, User::MENUS) ? $menu : ($user->menuVertical() ? 'horizontal' : 'vertical')])->save();

        return back();
    }
}
