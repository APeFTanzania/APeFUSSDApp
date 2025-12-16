<?php

use App\Http\Controllers\USSDController;
use App\Http\Controllers\VodacomUSSD;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');


// USSD Route
Route::get('/ussd', [USSDController::class, 'handleUSSD']);

// BodacomUSSD Route
Route::get('vodacom/ussd', [VodacomUSSD::class, 'handleUSSD']);

/*
{
    "INPUT": "*150*47#",
    "FSESSION": "SESS0001",
    "MSISDN": "255712345678",
    "NEW_REQUEST": "1",
    "SHORT_CODE": "*150*47#",
    "LOGIN": "test",
    "PASSWORD": "test123"


*/ 