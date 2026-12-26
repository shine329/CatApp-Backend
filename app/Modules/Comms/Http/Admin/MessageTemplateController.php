<?php

declare(strict_types=1);

namespace App\Modules\Comms\Http\Admin;

use App\Modules\Audit\Audit;
use App\Modules\Comms\Models\MessageTemplate;
use App\Modules\Events\Support\Errors;
use App\Shared\Http\Responses\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

/** Saved replies, `/api/v1/admin/message-templates` (`comms.view`). */
final class MessageTemplateController
{
    public function index(): JsonResponse
    {
        return ApiResponse::data(MessageTemplate::query()->orderBy('name')->orderBy('id')->get()->map(fn (MessageTemplate $t): array => $t->toConsole())->all());
    }

    public function store(Request $request): JsonResponse
    {
        return ApiResponse::created($this->save($request, new MessageTemplate, 'message_template.created'));
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $template = MessageTemplate::query()->find($id) ?? throw new HttpException(404, 'Template not found.');

        return ApiResponse::data($this->save($request, $template, 'message_template.updated'));
    }

    /** @return array<string, string> */
    private function save(Request $request, MessageTemplate $t, string $action): array
    {
        $name = $request->input('name');
        $body = $request->input('body');
        $channel = $request->input('channel', 'any');
        $name = is_string($name) ? trim($name) : '';
        $body = is_string($body) ? trim($body) : '';
        $errors = [];
        if ($name === '' || mb_strlen($name) > 80) {
            $errors['name'] = ['Enter a name of up to 80 characters'];
        }
        if ($body === '' || mb_strlen($body) > 4000) {
            $errors['body'] = ['Enter a message of up to 4000 characters'];
        }
        if (! is_string($channel) || ! in_array($channel, ['customer', 'partner', 'any'], true)) {
            $errors['channel'] = ['Choose customer, partner or any'];
        }
        if ($errors !== []) {
            throw Errors::invalid($errors);
        }
        $t->forceFill(['name' => $name, 'body' => $body, 'channel' => $channel])->save();
        Audit::record($action, $t, entityLabel: $name);

        return $t->toConsole();
    }
}
