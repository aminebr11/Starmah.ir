<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /** پیامِ نتیجه: برای درخواستِ axios به شکلِ JSON، برای بقیه بازگشت به همان صفحه. */
    protected function savedMessage(\Illuminate\Http\Request $request, string $message): \Illuminate\Http\RedirectResponse|\Illuminate\Http\JsonResponse
    {
        return $request->expectsJson() && ! $request->header('X-Inertia')
            ? response()->json(['message' => $message])
            : back()->with('flash', $message);
    }
}
