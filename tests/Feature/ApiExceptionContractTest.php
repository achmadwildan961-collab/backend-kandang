<?php

namespace Tests\Feature;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ApiExceptionContractTest extends TestCase
{
    public function test_response_exception_preserves_status_body_and_headers(): void
    {
        $response = response()->json(['message' => 'Conflict', 'errors' => [], 'version' => 2], 409, ['X-Contract' => 'v2']);
        $rendered = app(ExceptionHandler::class)->render(Request::create('/api/v1/test'), new HttpResponseException($response));
        $this->assertSame($response, $rendered);
        $this->assertSame(409, $rendered->getStatusCode());
        $this->assertSame('v2', $rendered->headers->get('X-Contract'));
    }

    public function test_api_status_headers_and_internal_error_redaction(): void
    {
        foreach ([401, 403, 404, 409, 422, 428, 429] as $status) {
            $response = app(ExceptionHandler::class)->render(Request::create('/api/v1/test'), new HttpException($status, 'Expected', null, ['Retry-After' => '60']));
            $this->assertSame($status, $response->getStatusCode());
            $this->assertSame('60', $response->headers->get('Retry-After'));
            $this->assertSame(['message' => 'Expected', 'errors' => []], json_decode($response->getContent(), true));
        }
        $response = app(ExceptionHandler::class)->render(Request::create('/api/v1/test'), new \RuntimeException('SECRET_SENTINEL'));
        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringNotContainsString('SECRET_SENTINEL', $response->getContent());
    }

    public function test_health_and_html_routes_are_unchanged(): void
    {
        $this->get('/up')->assertOk();
        $this->get('/missing-non-api')->assertNotFound()->assertHeader('Content-Type', 'text/html; charset=utf-8');
    }
}
