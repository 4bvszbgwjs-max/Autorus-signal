@if ($panel === 'dead-letters')
    <div class="heading"><h1>Очереди ошибок</h1></div>
    <section class="card">
        @if ($counts === null)
            <p>Очереди RabbitMQ недоступны.</p>
        @else
            <table>
                <thead><tr><th>Очередь</th><th>Ожидают обработки</th></tr></thead>
                <tbody>
                    @foreach ($counts as $queue => $count)
                        <tr><td>{{ $queue }}</td><td>{{ $count ?? 'Не создана' }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            <form method="post" action="{{ route('admin.dead-letters.replay') }}" data-confirm="Поставить следующий пакет из failed на повторную обработку?">
                @csrf
                <button class="button primary" type="submit" @disabled(!($counts['failed'] ?? 0))>Повторить следующий пакет</button>
            </form>
            <form method="post" action="{{ route('admin.dead-letters.quarantine') }}" data-confirm="Переместить следующий пакет без допустимого eventId в invalid?">
                @csrf
                <button class="button" type="submit" @disabled(!($counts['failed'] ?? 0))>Перенести неподходящий пакет в invalid</button>
            </form>
        @endif
    </section>
@elseif ($panel === 'templates')
    <div class="heading"><h1>Шаблоны уведомлений</h1></div>
    @if ($canEdit)
        <section class="card form-card">
            <h2>Новая версия</h2>
            <form method="post" action="{{ route('admin.templates.publish') }}">
                @csrf
                <div class="fields">
                    <div><label for="template-code">Код</label><input id="template-code" name="code" maxlength="64" pattern="[A-Za-z0-9_-]+" required value="{{ old('code') }}"></div>
                    <div><label for="template-locale">Язык</label><input id="template-locale" name="locale" maxlength="35" required value="{{ old('locale', 'ru') }}"></div>
                    <div><label for="template-subject">Тема</label><input id="template-subject" name="subject" maxlength="200" value="{{ old('subject') }}"></div>
                    <div><label for="template-short">Короткий текст</label><input id="template-short" name="shortContent" maxlength="200" value="{{ old('shortContent') }}"></div>
                    <div class="field wide"><label for="template-content">Текст</label><textarea id="template-content" name="content">{{ old('content') }}</textarea></div>
                    <div class="field wide"><label for="template-html">HTML</label><textarea id="template-html" name="htmlContent">{{ old('htmlContent') }}</textarea></div>
                </div>
                <button class="button primary" type="submit">Опубликовать версию</button>
            </form>
        </section>
    @endif
    <section class="card">
        <table>
            <thead><tr><th>Код</th><th>Язык</th><th>Версия</th><th>Тема</th></tr></thead>
            <tbody>
                @forelse ($templates as $template)
                    <tr><td>{{ $template->code }}</td><td>{{ $template->locale }}</td><td>{{ $template->version }}</td><td>{{ $template->subject }}</td></tr>
                @empty
                    <tr><td colspan="4">Шаблонов пока нет.</td></tr>
                @endforelse
            </tbody>
        </table>
        <footer class="pagination">
            @if ($templates->previousPageUrl()) <a href="{{ $templates->previousPageUrl() }}">Назад</a> @endif
            @if ($templates->nextPageUrl()) <a href="{{ $templates->nextPageUrl() }}">Далее</a> @endif
        </footer>
    </section>
@else
<div class="heading">
    <h1>{{ $panelTitle }}</h1>
    @if ($panel === 'accounts')
        <a class="button primary" href="{{ route('admin.account.create') }}">Добавить</a>
    @endif
</div>

@if ($panel === 'queue')
    <div class="queue-summary">
        <section class="card metric"><span>Ожидают обработки</span><strong>{{ $queue->sum('waiting') }}</strong></section>
        <section class="card metric"><span>Готовы к отправке</span><strong>{{ $queue->sum('ready') }}</strong></section>
        <section class="card metric"><span>Самая старая готовая отправка</span><strong>{{ $queue->max('oldest_seconds') === null ? '—' : \Carbon\CarbonInterval::seconds((int) $queue->max('oldest_seconds'))->cascade()->locale('ru')->forHumans(short: true, parts: 2) }}</strong></section>
    </div>
    <section class="card table-wrap" aria-label="Очередь по каналам">
        <table>
            <thead><tr><th>Канал</th><th>Ожидают</th><th>Готовы</th><th>Без адреса</th><th>В обработке</th><th>Возраст самой старой готовой</th></tr></thead>
            <tbody>
                @forelse($queue as $row)
                    <tr><td>{{ $row->channel }}</td><td>{{ $row->waiting }}</td><td>{{ $row->ready }}</td><td>{{ $row->missing_address }}</td><td>{{ $row->in_progress }}</td>
                    <td>{{ $row->oldest_seconds === null ? '—' : \Carbon\CarbonInterval::seconds((int) $row->oldest_seconds)->cascade()->locale('ru')->forHumans(short: true, parts: 2) }}</td></tr>
                @empty
                    <tr><td colspan="6" class="empty">Очередь пуста.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
    <h2 class="section-heading">Последние ошибки отправок за 24 часа</h2>
    <section class="card table-wrap">
        <table>
            <thead><tr><th>Канал</th><th>Код последней ошибки</th><th>Отправок с этой ошибкой</th></tr></thead>
            <tbody>
                @forelse($failures as $failure)
                    <tr><td>{{ $failure->channel }}</td><td>{{ $failure->deliveryError }}</td><td>{{ $failure->total }}</td></tr>
                @empty
                    <tr><td colspan="3" class="empty">Ошибок нет.</td></tr>
                @endforelse
            </tbody>
        </table>
    </section>
@elseif ($panel === 'account-form')
    <p><a href="{{ route('admin.accounts') }}">← К списку</a></p>
    <section class="card editor">
        <form method="post" action="{{ route('admin.account.save', ['id'=>$account?->id]) }}">
            @csrf
            <div class="fields">
                <div><label for="login">Логин</label><input id="login" name="login" value="{{ old('login', $account?->login) }}" maxlength="64" pattern="[A-Za-z0-9_\-]+" autocomplete="username" required></div>
                <div><label for="role">Роль</label><select id="role" name="role">
                    @foreach ($roles as $value => $label)
                        <option value="{{ $value }}" @selected(old('role', $account?->role ?? 'viewer') === $value)>{{ $label }}</option>
                    @endforeach
                </select></div>
                <div><label for="active">Доступ</label><select id="active" name="active">
                    <option value="1" @selected((string) old('active', (int) ($account?->active ?? true)) === '1')>Включён</option>
                    <option value="0" @selected((string) old('active', (int) ($account?->active ?? true)) === '0')>Отключён</option>
                </select></div>
                <div><label for="password">{{ $account ? 'Новый пароль' : 'Пароль' }}</label><input type="password" id="password" name="password" minlength="12" autocomplete="new-password" @required(!$account)></div>
                <div><label for="password_confirmation">Повтори пароль</label><input type="password" id="password_confirmation" name="password_confirmation" autocomplete="new-password" @required(!$account)></div>
            </div>
            @if ($account)<p>Чтобы сохранить прежний пароль, оставь оба поля пароля пустыми.</p>@endif
            <button class="button primary" type="submit">Сохранить</button>
        </form>
    </section>
@else
    <section class="card table-wrap">
        @if ($panel === 'accounts')
            <table><thead><tr><th>Логин</th><th>Роль</th><th>Доступ</th><th scope="col"><span class="visually-hidden">Действия</span></th></tr></thead>
            <tbody>
                @forelse ($accounts as $account)
                    <tr><td>{{ $account->login }}</td><td>{{ $roles[$account->role] }}</td><td>{{ $account->active ? 'Включён' : 'Отключён' }}</td><td><a href="{{ route('admin.account.edit', ['id'=>$account->id]) }}">Открыть</a></td></tr>
                @empty
                    <tr><td colspan="4" class="empty">Создай учётную запись администратора, чтобы включить вход по логину.</td></tr>
                @endforelse
            </tbody></table>
        @else
            @php
                $actions = ['create'=>'Создание', 'update'=>'Изменение', 'delete'=>'Удаление', 'import'=>'Импорт'];
            @endphp
            <table><thead><tr><th>Время (МСК)</th><th>Пользователь</th><th>Действие</th><th>Раздел</th><th>Запись</th><th>Количество</th></tr></thead>
            <tbody>
                @forelse ($audit as $entry)
                    <tr><td>{{ \Carbon\CarbonImmutable::parse($entry->occurred_at)->setTimezone('Europe/Moscow')->format('d.m.Y H:i:s') }}</td>
                    <td>{{ $entry->actor }} @if($entry->actor_id !== null) <small>ID {{ $entry->actor_id }}</small> @endif</td><td>{{ $actions[$entry->action] ?? $entry->action }}</td>
                    <td>{{ $sections[$entry->resource]['title'] ?? 'Учётные записи' }}</td><td>{{ $entry->reference ?? '—' }}</td><td>{{ $entry->record_count ?? '—' }}</td></tr>
                @empty
                    <tr><td colspan="6" class="empty">Действий пока нет.</td></tr>
                @endforelse
            </tbody></table>
        @endif
        @php
            $pages = $panel === 'accounts' ? $accounts : $audit;
        @endphp
        <footer class="pagination">
            @if ($pages->previousPageUrl()) <a href="{{ $pages->previousPageUrl() }}">Назад</a> @endif
            @if ($pages->nextPageUrl()) <a href="{{ $pages->nextPageUrl() }}">Далее</a> @endif
        </footer>
    </section>
@endif

@endif
