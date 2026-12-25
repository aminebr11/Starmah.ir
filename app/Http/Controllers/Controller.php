<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /** پیامِ نتیجه: برای درخواستِ axios به شکلِ JSON، برای بقیه بازگشت به همان صفحه. */
    protected function savedMessage(\Illuminate\Http\Request $request, string $message, array $extra = []): \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
    {
        return $request->expectsJson() && ! $request->header('X-Inertia')
            ? response()->json(['message' => $message] + $extra)
            : back()->with('flash', $message);
    }
}
