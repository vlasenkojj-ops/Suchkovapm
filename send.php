<?php
/**
 * Обработчик формы «Оставить заявку» для thepm.ru (хостинг reg.ru, PHP 8).
 * Заявка → письмо на почту мастера, сообщение во ВКонтакте (оба сервиса ООО «ВК», РФ) и в мессенджер MAX (ООО «МАХ», РФ).
 * Защита от ботов: поле-ловушка, метка времени (форму нельзя отправить быстрее 3 секунд),
 * только номера РФ, Yandex SmartCaptcha (если заданы ключи), не чаще одной заявки в 30 секунд с IP.
 * По SMS мастеру уходит ТОЛЬКО сигнал «Новая заявка» без имени и телефона клиента.
 * Настройки (адреса, токены) — в config.php рядом с этим файлом. Персональные данные в файлы не пишутся.
 */
header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex');

function out($ok, $msg = '') { echo json_encode(['ok' => $ok, 'msg' => $msg], JSON_UNESCAPED_UNICODE); exit; }

$cfgFile = __DIR__ . '/config.php';
if (!is_file($cfgFile)) out(false, 'Форма временно не работает. Позвоните, пожалуйста: +7 993 769-32-33');
$cfg = require $cfgFile;

// секрет для метки времени: из config.php, а если не задан — из содержимого config.php (там токены, снаружи его не прочитать)
$secret = (string)($cfg['form_secret'] ?? '');
if ($secret === '') $secret = hash('sha256', (string)file_get_contents($cfgFile) . __FILE__);

// GET send.php?t=1 — страница берёт метку времени, когда посетитель начал заполнять форму
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && isset($_GET['t'])) {
    header('Cache-Control: no-store');
    $ts = (string)time();
    echo json_encode(['ok' => true, 't' => $ts . '.' . substr(hash_hmac('sha256', $ts, $secret), 0, 32)]); exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') { http_response_code(405); out(false, 'Метод не поддерживается'); }

// ловушка для ботов: скрытое поле должно быть пустым
if (!empty($_POST['website'])) out(true);

// метка времени: выдана этим сайтом, форму заполняли не меньше 3 секунд и не дольше 6 часов
$ft = explode('.', (string)($_POST['ft'] ?? ''));
$age = isset($ft[1]) && ctype_digit($ft[0]) && hash_equals(substr(hash_hmac('sha256', $ft[0], $secret), 0, 32), $ft[1])
     ? time() - (int)$ft[0] : -1;
if ($age < 3 || $age > 6 * 3600) out(false, 'Не получилось отправить заявку. Обновите страницу и попробуйте ещё раз или позвоните: +7 993 769-32-33');

$name  = trim((string)($_POST['name'] ?? ''));
$phone = trim((string)($_POST['phone'] ?? ''));
$agree = !empty($_POST['agree']);
$digits = preg_replace('/\D+/', '', $phone);

if ($name === '' || mb_strlen($name) > 60)       out(false, 'Укажите имя');
// только номера РФ: +7 / 8 и 10 цифр, код начинается с 3, 4, 8 или 9 (план нумерации Минцифры)
if (strlen($digits) === 11 && ($digits[0] === '8' || $digits[0] === '7')) $digits = substr($digits, 1);
if (strlen($digits) !== 10 || strpos('3489', $digits[0]) === false || preg_match('/^(\d)\1+$/', $digits))
    out(false, 'Укажите российский номер телефона полностью: +7 и 10 цифр');
if (!$agree)                                      out(false, 'Отметьте согласие на обработку данных');

// Yandex SmartCaptcha (невидимая): проверяем токен на сервере Яндекса.
// Документация: yandex.cloud/ru/docs/smartcaptcha/concepts/validation. Если сервис не ответил — пропускаем заявку, как советует Яндекс
if (!empty($cfg['captcha_secret'])) {
    $tok = (string)($_POST['smart-token'] ?? '');
    if ($tok === '') out(false, 'Подтвердите, что вы не робот, и отправьте ещё раз');
    $ch = curl_init('https://smartcaptcha.cloud.yandex.ru/validate');
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 5,
        CURLOPT_POSTFIELDS => http_build_query(['secret' => $cfg['captcha_secret'], 'token' => $tok, 'ip' => $_SERVER['REMOTE_ADDR'] ?? ''])]);
    $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
    if ($code === 200) {
        $j = json_decode((string)$r, true);
        if (($j['status'] ?? '') !== 'ok') out(false, 'Проверка «я не робот» не пройдена. Обновите страницу и попробуйте ещё раз');
    }
}

// не чаще одной заявки в 30 секунд с одного адреса (храним только хеш IP и время)
$lock = sys_get_temp_dir() . '/thepm_' . md5(($_SERVER['REMOTE_ADDR'] ?? '') . 'salt-thepm');
if (is_file($lock) && time() - filemtime($lock) < 30) out(false, 'Заявка уже отправлена, подождите немного');
@touch($lock);

$name  = preg_replace('/[\r\n\t]+/', ' ', strip_tags($name));
$phone = preg_replace('/[^\d+\-() ]/', '', $phone);
$when  = (new DateTime('now', new DateTimeZone('Europe/Moscow')))->format('d.m.Y H:i');
// дополнительные поля подробной заявки: только значения из списков на сайте, всё прочее отбрасываем
$pick = function ($key, array $allowed) {
    $v = $_POST[$key] ?? [];
    $v = array_map('strval', is_array($v) ? $v : [$v]);
    return implode(', ', array_values(array_intersect($allowed, $v)));
};
$zone    = $pick('zone', ['Брови', 'Губы', 'Межресничка', 'Исправить чужую работу', 'Удаление', 'Пока не знаю']);
$before  = $pick('before', ['Нет, будет впервые', 'Да, нужно обновить', 'Да, нужно исправить или удалить']);
$contact = $pick('contact', ['Звонок', 'WhatsApp', 'Max', 'Telegram']);
$time    = $pick('time', ['Утром, 9–12', 'Днём, 12–17', 'Вечером, 17–21', 'В любое время']);
$full = ($_POST['mode'] ?? '') === 'full';
$text  = "Новая заявка с сайта thepm.ru\nИмя: $name\nТелефон: $phone\n";
if ($full) {
    $text .= "Зона: " . ($zone ?: 'не выбрана') . "\nПерманент раньше: " . ($before ?: 'не указано')
           . "\nКак связаться: " . ($contact ?: 'не указано') . "\nУдобное время: " . ($time ?: 'не указано') . "\n";
} else {
    $text .= "Запрос: бесплатная консультация (быстрая заявка)\n";
}
$text .= "Время (МСК): $when\nСогласие на обработку ПД: да";
// заказ подарочного сертификата (конструктор на сайте): текст собирает страница, здесь чистим и ограничиваем
$gift = trim(strip_tags((string)($_POST['gift'] ?? '')));
if ($gift !== '') {
    $gift = mb_substr(preg_replace('/[^\S\n]+/u', ' ', $gift), 0, 900);
    $text = "Заказ ПОДАРОЧНОГО СЕРТИФИКАТА с сайта thepm.ru\nИмя: $name\nТелефон: $phone\n$gift\nВремя (МСК): $when\nСогласие на обработку ПД: да";
    // ссылка на готовый сертификат: открывается на сайте, мастер может поправить текст и скачать картинку
    $gc = (string)($_POST['gc'] ?? '');
    if ($gc !== '' && preg_match('/^[A-Za-z0-9_-]{4,2000}$/', $gc)) $text .= "\n\nОткрыть и скачать сертификат: https://thepm.ru/?gc=$gc#gift";
}
// номер посетителя Яндекс Метрики (ClientID) — есть, только если посетитель принял аналитические cookies; нужен для отметки «пришла на процедуру»
$cid = preg_replace('/\D+/', '', (string)($_POST['cid'] ?? ''));
if ($cid !== '' && strlen($cid) <= 30) $text .= "\nНомер посетителя в Метрике: $cid";

function post_url($url, array $data) {
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($data),
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10]);
        $r = curl_exec($ch); curl_close($ch); return $r;
    }
    $ctx = stream_context_create(['http' => ['method' => 'POST', 'timeout' => 10,
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => http_build_query($data)]]);
    return @file_get_contents($url, false, $ctx);
}

$sent = false;

// 1. Письмо. Отправитель — ящик НА ДОМЕНЕ (иначе mail.ru отклоняет письма, см. справку reg.ru про DMARC)
if (!empty($cfg['mail_to']) && !empty($cfg['mail_from'])) {
    $subject = '=?UTF-8?B?' . base64_encode(($gift !== '' ? 'Сертификат с сайта: ' : 'Заявка с сайта: ') . $name) . '?=';
    $headers = "From: =?UTF-8?B?" . base64_encode('Сайт thepm.ru') . "?= <{$cfg['mail_from']}>\r\n"
             . "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit";
    if (@mail($cfg['mail_to'], $subject, $text, $headers, '-f' . $cfg['mail_from'])) $sent = true;
}

// 2. ВКонтакте: сообщение от имени сообщества мастеру (нужен ключ сообщества с правом на сообщения
//    и разрешённые сообщения от сообщества у получателя)
if (!empty($cfg['vk_token']) && !empty($cfg['vk_peer_id'])) {
    // получатель: числовой id (peer_id) или короткий адрес страницы (domain), см. dev.vk.com/ru/method/messages.send
    $to = trim((string)$cfg['vk_peer_id']);
    $who = ctype_digit($to) ? ['peer_id' => $to] : ['domain' => preg_replace('~^.*vk\.(com|ru)/~', '', $to)];
    $r = post_url('https://api.vk.com/method/messages.send', $who + [
        'random_id' => random_int(1, 2147483647), // в пределах int32
        'message' => $text, 'access_token' => $cfg['vk_token'], 'v' => $cfg['vk_api_version'] ?? '5.199']);
    $j = $r ? json_decode($r, true) : null;
    if (isset($j['response'])) $sent = true;
}

// 3. MAX: сообщение от бота мастера. Бот создаёт ИП на платформе MAX для партнёров (business.max.ru),
//    Лидия один раз нажимает «Начать» в чате с ботом, её user_id вписываем в config.php.
//    Документация: dev.max.ru/docs-api/methods/POST/messages (заголовок Authorization: токен, до 4000 символов)
if (!empty($cfg['max_token']) && !empty($cfg['max_user_id']) && function_exists('curl_init')) {
    foreach (['https://platform-api2.max.ru', 'https://platform-api.max.ru'] as $host) {
        $ch = curl_init($host . '/messages?user_id=' . rawurlencode((string)$cfg['max_user_id']));
        curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10,
            CURLOPT_HTTPHEADER => ['Authorization: ' . $cfg['max_token'], 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode(['text' => mb_substr($text, 0, 4000)], JSON_UNESCAPED_UNICODE)]);
        $r = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        if ($code === 200) { $sent = true; break; }
    }
}

// 4. SMS мастеру через SMS Aero: только сигнал, БЕЗ имени и телефона клиента
//    документация: smsaero.ru/integration/documentation/api/ (GET /v2/sms/send, Basic Auth: email + API-ключ)
if (!empty($cfg['sms_email']) && !empty($cfg['sms_api_key']) && !empty($cfg['sms_phone'])) {
    $q = http_build_query(['number' => preg_replace('/\D+/', '', $cfg['sms_phone']),
        'text' => 'Новая заявка с сайта thepm.ru. Данные на почте и во ВК',
        'sign' => $cfg['sms_sign'] ?? 'SMS Aero']);
    $url = 'https://gate.smsaero.ru/v2/sms/send?' . $q;
    $auth = $cfg['sms_email'] . ':' . $cfg['sms_api_key'];
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_USERPWD => $auth]);
        curl_exec($ch); curl_close($ch);
    } else {
        @file_get_contents($url, false, stream_context_create(['http' => ['timeout' => 10,
            'header' => 'Authorization: Basic ' . base64_encode($auth)]]));
    }
}

if (!$sent) out(false, 'Не получилось отправить заявку. Позвоните, пожалуйста: +7 993 769-32-33');
out(true);
