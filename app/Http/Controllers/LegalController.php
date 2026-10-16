<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Legal\PolicyDocument;
use Illuminate\Contracts\View\View;

class LegalController extends Controller
{
    public function terms(PolicyDocument $document): View
    {
        return view('legal.show', ['policy' => $document->load('terms')]);
    }

    public function privacy(PolicyDocument $document): View
    {
        return view('legal.show', ['policy' => $document->load('privacy')]);
    }
}
