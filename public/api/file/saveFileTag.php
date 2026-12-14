<?php
// public/api/file/saveFileTag.php

/**
 * @OA\Post(
 *   path="/api/file/saveFileTag.php",
 *   summary="Save tags for a file (or delete one)",
 *   description="File tag changes require write access and, for non-admins, ownership. Deleting an entry from the source-wide shared palette requires an administrator.",
 *   operationId="saveFileTag",
 *   tags={"Tags"},
 *   security={{"cookieAuth": {}}},
 *   @OA\Parameter(name="X-CSRF-Token", in="header", required=true, @OA\Schema(type="string")),
 *   @OA\RequestBody(
 *     required=true,
 *     @OA\JsonContent(
 *       required={"folder","file"},
 *       @OA\Property(property="folder", type="string", example="root"),
 *       @OA\Property(property="file", type="string", example="doc.md"),
 *       @OA\Property(property="sourceId", type="string", example="local"),
 *       @OA\Property(
 *         property="tags",
 *         type="array",
 *         @OA\Items(
 *           type="object",
 *           @OA\Property(property="name", type="string", example="work"),
 *           @OA\Property(property="color", type="string", example="#ff0000")
 *         ),
 *         example={{"name":"work","color":"#ff0000"},{"name":"urgent","color":"#00ff00"}}
 *       ),
 *       @OA\Property(property="deleteGlobal", type="boolean", example=false),
 *       @OA\Property(property="tagToDelete", type="string", nullable=true, example=null)
 *     )
 *   ),
 *   @OA\Response(response=200, description="Save result (model-defined)"),
 *   @OA\Response(response=400, description="Invalid input"),
 *   @OA\Response(response=401, description="Unauthorized"),
 *   @OA\Response(response=403, description="Forbidden"),
 *   @OA\Response(response=500, description="Internal error")
 * )
 */

require_once __DIR__ . '/../../../config/config.php';

$fileController = new \FileRise\Http\Controllers\FileController();
$fileController->saveFileTag();
