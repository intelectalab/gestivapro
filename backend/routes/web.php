<?php

use Illuminate\Support\Facades\Route;

/*
 * El backend solo sirve la API (/api). La aplicación web es el frontend de React.
 * La raíz no muestra la página de bienvenida de Laravel para no revelar la versión (punto S11).
 */
Route::get('/', fn () => response()->json(['message' => 'Sello de Software API']));
