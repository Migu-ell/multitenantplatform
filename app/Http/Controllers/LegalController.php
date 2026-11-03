<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Legal\PolicyDocument;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;

class LegalController extends Controller
{
    public function terms(PolicyDocument $document): View
    {
        return view('legal.show', [
            'policy' => $document->load('terms'),
            'returnPath' => $this->returnPath(),
        ]);
    }

    public function privacy(PolicyDocument $document): View
    {
        return view('legal.show', [
            'policy' => $document->load('privacy'),
            'returnPath' => $this->returnPath(),
        ]);
    }

    private function returnPath(): string
    {
        if (tenancy()->initialized) {
            return Auth::guard('web')->check() ? '/dashboard' : '/login';
        }

        return Auth::guard('central')->check() ? '/admin/dashboard' : '/';
    }
}
