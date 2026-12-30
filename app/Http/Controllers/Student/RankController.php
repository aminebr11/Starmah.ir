<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Services\PointsAnalytics;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** «رتبه‌ی من»: جای خودِ دانش‌آموز در کلاس، برای هر هفته، هر ماه و کل. */
class RankController extends Controller
{
    public function __invoke(Request $request, PointsAnalytics $points): Response
    {
        return Inertia::render('Student/Rank', ['ranks' => $points->myRanks($request->user())]);
    }
}
