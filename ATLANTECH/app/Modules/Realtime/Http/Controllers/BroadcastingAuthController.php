<?php

namespace App\Modules\Realtime\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Realtime\Http\Requests\BroadcastingAuthRequest;
use App\Modules\Realtime\Mobile\MobileSocket;
use App\Modules\Shared\Audit\AuditService;
use App\Modules\Shared\Errors\ApiProblemException;
use App\Modules\Shared\Errors\ErrorCode;
use Illuminate\Contracts\Broadcasting\Factory as BroadcastFactory;
use Illuminate\Http\JsonResponse;

/**
 * `POST /api/v1/broadcasting/auth` (CT-06 §1): signs the caller's own channel for one Reverb connection. The token, device,
 * account and app version are checked before, in `port.api`; Reverb itself knows no users and trusts only this signature.
 *
 * Not `Broadcast::routes()`: that also answers GET, and with the `log` driver it answers 200 without a signature.
 */
class BroadcastingAuthController extends Controller
{
    public function __construct(
        private readonly BroadcastFactory $broadcasting,
        private readonly MobileSocket $socket,
        private readonly AuditService $audit,
    ) {}

    /**
     * @throws ApiProblemException 403 FORBIDDEN for any channel but the caller's own, audited; 503 SERVICE_UNAVAILABLE when
     *                             this server has no live updates.
     */
    public function __invoke(BroadcastingAuthRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($request->validated('channel_name') !== MobileSocket::channelOf($user->id)) {
            $this->audit->rejectedAttempt(
                $request->method().' /'.$request->path(),
                ErrorCode::Forbidden,
                'channel_not_own',
                $user->id,
                $user->username,
                'users',
                $user->id,
            );

            throw new ApiProblemException(ErrorCode::Forbidden);
        }

        if ($this->socket->address() === null) {
            throw new ApiProblemException(ErrorCode::ServiceUnavailable);
        }

        return response()->json($this->broadcasting->connection()->validAuthenticationResponse($request, true));
    }
}
