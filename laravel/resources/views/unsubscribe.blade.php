<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Отказ от рекламных уведомлений</title>
</head>
<body>
    <main>
        <h1>Отказ от рекламных уведомлений</h1>
        @if ($confirmed)
            <p>Рекламные уведомления отключены. Сервисные уведомления продолжат приходить.</p>
        @else
            <form method="post">
                @csrf
                <button type="submit">Отключить рекламные уведомления</button>
            </form>
        @endif
    </main>
</body>
</html>
