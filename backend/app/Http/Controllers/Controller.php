<?php

namespace App\Http\Controllers;

use OpenApi\Attributes as OA;

#[OA\Info(
    version: "1.0.0",
    title: "API E-Mobilier",
    description: "Documentation OpenAPI / Swagger des endpoints de la plateforme E-Mobilier."
)]
#[OA\Server(
    url: "/",
    description: "Serveur API E-Mobilier"
)]
#[OA\SecurityScheme(
    securityScheme: "sanctum",
    type: "http",
    scheme: "bearer",
    bearerFormat: "JWT",
    description: "Token Laravel Sanctum (Bearer Token)"
)]
abstract class Controller
{
    //
}
