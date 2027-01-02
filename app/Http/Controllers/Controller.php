<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Api;
use App\Support\Cast;
use App\Support\Logger;
use App\Support\Settings;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Str;

class Controller extends BaseController
{
    use AuthorizesRequests, DispatchesJobs, ValidatesRequests;

    /** @var ?list<string> */
    protected ?array $extraFields = null;

    /** @var ?list<string> */
    protected ?array $extraSettingNames = null;

    /**
     * 返回成功信息
     *
     * @param  mixed  $data
     * @param  mixed  $msg
     * @return array<string, mixed>
     */
    public function success($data, $msg = null): array
    {
        if ($msg === null) {
            $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
            $caller = $backtrace[1];
            $msg = $this->getReturnMsg($caller);
        }

        return Api::successWithContext($msg, $data);
    }

    /**
     * 返回失败信息，目前对于失败信息不需要包装
     *
     * @param  mixed  $data
     * @param  mixed  $msg
     * @return array<string, mixed>
     */
    public function fail($data, $msg = null): array
    {
        if ($msg === null) {
            $backtrace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2);
            $caller = $backtrace[1];
            $msg = $this->getReturnMsg($caller);
        }

        return Api::failWithContext($msg, $data);
    }

    /**
     * @param  array<int|string, mixed>  $backtrace
     * @return mixed
     */
    protected function getReturnMsg(array $backtrace)
    {
        $title = Cast::toStr($this->title ?? '');
        if (empty($title)) {
            $title = Cast::toStr($backtrace['class'] ?? null);
            $pos = strripos($title, '\\');
            $title = substr($title, $pos + 1);
            $title = str_replace('Controller', '', $title);
        }
        $action = Cast::toStr($backtrace['function'] ?? null);
        $map = [
            'index' => 'list',
            'show' => 'detail',
            'update' => 'update',
            'destroy' => 'delete',
        ];
        if (isset($map[$action])) {
            $action = $map[$action];
        }

        return Str::slug("$title.$action", '.');
    }

    /** @param  mixed  $field */
    protected function hasExtraField(Request $request, $field): bool
    {
        if ($this->extraFields === null) {
            $extraFieldsStr = $request->input('extra_fields', '');
            $this->extraFields = is_string($extraFieldsStr) ? explode(',', $extraFieldsStr) : [];
        }
        Logger::writeWithContext((string) sprintf('field: %s, extraFields: %s', Cast::toStr($field), json_encode($this->extraFields)), (string) 'info', (bool) false);

        return in_array($field, $this->extraFields);
    }

    /**
     * @param  array<int|string, mixed>  $additional
     * @param  array<int|string, mixed>  $names
     */
    protected function appendExtraSettings(Request $request, array &$additional, array $names): void
    {
        if ($this->extraSettingNames === null) {
            $extraSettingStr = $request->input('extra_settings', '');
            $this->extraSettingNames = is_string($extraSettingStr) ? explode(',', $extraSettingStr) : [];
        }
        $results = [];
        foreach ($names as $name) {
            if (in_array($name, $this->extraSettingNames)) {
                $results[Cast::toStr($name)] = Settings::get(Cast::toStr($name));
            }
        }
        if (! empty($results)) {
            $additional['extra_settings'] = $results;
        }
    }
}
