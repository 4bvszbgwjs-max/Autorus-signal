<?php

namespace App\Http;

use App\Admin\AdminAccounts;
use App\Notifications\NotificationTemplates;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminTemplatesController
{
    public function index(NotificationTemplates $templates)
    {
        return view('admin', [
            'resource' => null, 'panel' => 'templates', 'panelTitle' => 'Шаблоны уведомлений',
            'templates' => $templates->query()->orderByDesc('id')->simplePaginate(25),
        ]);
    }

    public function publish(Request $request, NotificationTemplates $templates)
    {
        $actor = $request->attributes->get('admin');
        $version = DB::transaction(function () use ($templates, $request, $actor): int {
            $version = $templates->publish($request->all());
            AdminAccounts::audit($actor->login, 'publish', 'template', (string) $request->input('code'), actorId: $actor->id ?? null);

            return $version;
        }, 3);

        return redirect()->route('admin.templates')->with('status', 'Опубликована версия '.$version.'.');
    }
}
