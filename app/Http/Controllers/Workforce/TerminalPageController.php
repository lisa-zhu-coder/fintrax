<?php

namespace App\Http\Controllers\Workforce;

use App\Http\Controllers\Controller;
use Illuminate\View\View;

class TerminalPageController extends Controller
{
    public function __invoke(): View
    {
        return view('workforce.terminal');
    }
}
