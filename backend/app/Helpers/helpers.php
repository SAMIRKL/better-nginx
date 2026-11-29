<?php

use Illuminate\Support\Facades\Response;
use Negartarh\APIWrapper\Facades\APIResponse;

if (! function_exists('bn_error_response')) {
	/**
	 * Same envelope as APIResponse, but returned instead of thrown.
	 * APIResponse::make() throws for >= 400 which we can't do inside exception renderers.
	 */
	function bn_error_response(int $status, mixed $errors, string $message)
	{
		return Response::make(APIResponse::wrap($errors, $status, $message), $status);
	}
}

if (! function_exists('bn_sha256')) {
	function bn_sha256(?string $content): ?string
	{
		return $content === null ? null : hash('sha256', $content);
	}
}
