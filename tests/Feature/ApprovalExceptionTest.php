<?php

namespace Tests\Feature;

use App\Domain\Approval\ApprovalException;
use Illuminate\Http\Request;
use Tests\TestCase;

class ApprovalExceptionTest extends TestCase
{
    public function test_approval_exception_maps_to_api_envelope(): void
    {
        $exception = ApprovalException::selfApprovalForbidden();
        $array = $exception->toArray();
        $this->assertSame(ApprovalException::SELF_APPROVAL_FORBIDDEN, $array['code']);
        $this->assertSame(['reason' => 'self_approval'], $array['errors']);

        $response = $exception->render(Request::create('/api/v1/approvals/approve', 'POST'));
        $this->assertSame(422, $response->getStatusCode());
        $payload = json_decode((string) $response->getContent(), true);
        $this->assertIsArray($payload);
        $this->assertSame('SELF_APPROVAL_FORBIDDEN', $payload['code']);
        $this->assertSame('Submitter cannot approve their own request.', $payload['message']);
        $this->assertSame(['reason' => 'self_approval'], $payload['errors']);
        $this->assertArrayHasKey('request_id', $payload);

        $this->assertSame(403, ApprovalException::forbidden()->render(Request::create('/x', 'POST'))->getStatusCode());
        $this->assertSame(404, ApprovalException::notFound('change_order', 1)->httpStatus);
        $this->assertSame(409, ApprovalException::notPending('approved')->httpStatus);
        $this->assertSame(422, ApprovalException::routeNotFound('change_order')->httpStatus);
    }
}
