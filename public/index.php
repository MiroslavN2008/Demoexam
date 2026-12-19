<?php
session_start();
$db = new PDO('sqlite:' . dirname(__DIR__) . '/shop.sqlite');
$db->exec('PRAGMA foreign_keys=ON');
function rows($sql, $args = []) {
    global $db;
    $query = $db->prepare($sql);
    $query->execute($args);
    return $query->fetchAll(PDO::FETCH_ASSOC);
}
function h($value) { return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8'); }
function go($page) { header('Location: ?page=' . $page); exit; }
$_SESSION['csrf'] ??= bin2hex(random_bytes(24));
$token = $_SESSION['csrf'];
$user = $_SESSION['user'] ?? null;
$admin = ($user['role'] ?? '') === 'Администратор';
$staff = $admin || ($user['role'] ?? '') === 'Менеджер';
$page = $_GET['page'] ?? ($user ? 'products' : 'login');
$error = '';
$product = [
    'sku'=>['Артикул','text'], 'name'=>['Название','text'], 'unit_id'=>['Единица','units'],
    'price'=>['Цена','number'], 'supplier_id'=>['Поставщик','suppliers'],
    'manufacturer_id'=>['Производитель','manufacturers'], 'category_id'=>['Категория','categories'],
    'discount'=>['Скидка','number'], 'stock'=>['Остаток','number'], 'description'=>['Описание','text']
];
$order = [
    'ordered'=>['Дата заказа','date'], 'delivery'=>['Дата выдачи','date'],
    'pickup_id'=>['Пункт выдачи','pickup'], 'user_id'=>['Клиент','users'],
    'code'=>['Код получения','number'], 'status_id'=>['Статус','statuses']
];
$editing = ['product'=>['products','sku',$product], 'order'=>['orders','id',$order]];
if ((isset($editing[$page]) && !$admin) || ($page === 'orders' && !$staff)) {
    http_response_code(403);
    exit('Доступ запрещён.');
}
$id = $_GET['id'] ?? '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hash_equals($token, (string)($_POST['csrf'] ?? ''))) throw new RuntimeException('Обновите страницу.');
        $action = $_POST['action'] ?? '';
        if ($action === 'login') {
            $account = rows('SELECT u.*,r.name role FROM users u JOIN roles r ON r.id=u.role_id WHERE login=?', [trim($_POST['login'])])[0] ?? null;
            if (!$account || !password_verify($_POST['password'], $account['password'])) throw new RuntimeException('Проверьте логин и пароль.');
            session_regenerate_id(true);
            unset($account['password']);
            $_SESSION['user'] = $account;
            go('products');
        }
        if ($action === 'logout') {
            session_destroy();
            go('login');
        }
        if (!$admin || !isset($editing[$page])) throw new RuntimeException('Доступ запрещён.');
        [$table,$key,$fields] = $editing[$page];
        $destination = $page === 'product' ? 'products' : 'orders';
        if ($action === 'delete' && $id !== '') {
            rows("DELETE FROM $table WHERE $key=?",[$id]);
            go($destination);
        }
        if ($action !== 'save') throw new RuntimeException('Выберите действие.');
        $data = [];
        foreach ($fields as $field=>[$label,$kind]) {
            if ($field === 'sku' && $id !== '') continue;
            $value = trim($_POST[$field] ?? '');
            if ($value === '') throw new RuntimeException("Заполните поле «$label».");
            if ($kind === 'number' && (!is_numeric($value) || $value < 0 ||
                ($field !== 'price' && filter_var($value,FILTER_VALIDATE_INT) === false) ||
                ($field === 'discount' && $value > 100))) throw new RuntimeException("Проверьте поле «$label».");
            if ($kind === 'date') {
                $date = DateTimeImmutable::createFromFormat('!Y-m-d',$value);
                if (!$date || $date->format('Y-m-d') !== $value) throw new RuntimeException("Проверьте поле «$label».");
            }
            $data[$field] = $value;
        }
        $items = [];
        if ($page === 'order') {
            foreach (explode(',', $_POST['items'] ?? '') as $item) {
                if (!preg_match('/^\s*([^:]+):\s*([1-9][0-9]*)\s*$/u', $item, $match)) {
                    throw new RuntimeException('Укажите позиции в формате Артикул:Количество через запятую.');
                }
                $sku = trim($match[1]);
                $items[$sku] = ($items[$sku] ?? 0) + (int)$match[2];
            }
            if ($data['delivery'] < $data['ordered']) throw new RuntimeException('Дата выдачи должна быть не раньше даты заказа.');
        }
        $newPhoto = null;
        $oldPhoto = null;
        $db->beginTransaction();
        if ($page === 'product' && ($_FILES['photo']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            $photo = $_FILES['photo'];
            $info = $photo['error'] === UPLOAD_ERR_OK ? @getimagesize($photo['tmp_name']) : false;
            $extensions = [IMAGETYPE_JPEG=>'jpg',IMAGETYPE_PNG=>'png'];
            if (!$info || !isset($extensions[$info[2]]) || $info[0]>300 || $info[1]>200) {
                throw new RuntimeException('Выберите JPEG или PNG размером до 300 × 200 пикселей.');
            }
            $oldPhoto = rows('SELECT photo FROM products WHERE sku=?',[$id])[0]['photo'] ?? null;
            $newPhoto = 'upload-' . bin2hex(random_bytes(12)) . '.' . $extensions[$info[2]];
            if (!move_uploaded_file($photo['tmp_name'],__DIR__.'/images/'.$newPhoto)) {
                $newPhoto = null;
                throw new RuntimeException('Не удалось сохранить изображение.');
            }
            $data['photo'] = $newPhoto;
        }
        $columns = array_keys($data);
        if ($id === '') {
            rows("INSERT INTO $table (".implode(',', $columns).') VALUES ('.implode(',',array_fill(0,count($data),'?')).')',array_values($data));
            $saved = $db->lastInsertId();
        } else {
            rows("UPDATE $table SET ".implode(',',array_map(fn($field)=>"$field=?",$columns))." WHERE $key=?",[...array_values($data),$id]);
            $saved = $id;
        }
        if ($page === 'order') {
            rows('DELETE FROM order_items WHERE order_id=?',[$saved]);
            foreach ($items as $sku=>$quantity) rows('INSERT INTO order_items VALUES (?,?,?)',[$saved,$sku,$quantity]);
        }
        $db->commit();
        if ($oldPhoto && !rows('SELECT 1 FROM products WHERE photo=?',[$oldPhoto])) {
            @unlink(__DIR__.'/images/'.basename($oldPhoto));
        }
        go($destination);
    } catch (RuntimeException $exception) {
        if ($db->inTransaction()) $db->rollBack();
        if (!empty($newPhoto)) @unlink(__DIR__.'/images/'.$newPhoto);
        $error = $exception instanceof PDOException
            ? 'Не удалось сохранить изменение. Проверьте уникальность артикула, выбранные значения и связи с заказами.'
            : $exception->getMessage();
    }
}
$titles = ['login'=>'Вход','products'=>'Товары','orders'=>'Заказы','product'=>'Карточка товара','order'=>'Карточка заказа'];
?>
<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($titles[$page] ?? 'ООО «Обувь»') ?></title><link rel="icon" href="images/Icon.ico">
<link rel="stylesheet" href="style.css"></head><body>
<header><img src="images/Icon.png" alt=""><strong>ООО «Обувь»</strong><span><?= h($user['name'] ?? '') ?></span>
<?php if ($page !== 'login'): ?><form method="post" action="?page=login"><input type="hidden" name="csrf" value="<?= h($token) ?>"><button name="action" value="logout">Выйти</button></form><?php endif ?>
</header><main><h1><?= h($titles[$page] ?? 'Страница не найдена') ?></h1>
<?php if ($error): ?><p role="alert">⚠ Ошибка. <?= h($error) ?></p><?php endif ?>
<?php if ($page === 'login'): ?>
<form method="post" class="editor"><input type="hidden" name="csrf" value="<?= h($token) ?>">
<label>Логин<input name="login" required autocomplete="username"></label>
<label>Пароль<input name="password" type="password" required autocomplete="current-password"></label>
<button name="action" value="login">Войти</button><a href="?page=products">Войти как гость</a></form>
<?php elseif ($page === 'products'): ?>
<?php if ($staff): ?><nav><a href="?page=orders">Заказы</a><?php if ($admin): ?> <a href="?page=product">Добавить товар</a><?php endif ?></nav>
<div class="filters"><label>Поиск<input id="search"></label><label>Поставщик<select id="supplier"><option value="">Все поставщики</option>
<?php foreach(rows('SELECT name FROM suppliers ORDER BY name') as $row): ?><option><?= h($row['name']) ?></option><?php endforeach ?>
</select></label><label>Остаток<select id="sort"><option value="">По умолчанию</option><option value="1">По возрастанию</option><option value="-1">По убыванию</option></select></label></div><?php endif ?>
<div id="products">
<?php foreach(rows('SELECT p.*,s.name supplier,m.name manufacturer,c.name category,u.name unit FROM products p JOIN suppliers s ON s.id=p.supplier_id JOIN manufacturers m ON m.id=p.manufacturer_id JOIN categories c ON c.id=p.category_id JOIN units u ON u.id=p.unit_id ORDER BY p.rowid') as $p): ?>
<article data-search="<?= h(implode(' ',array_intersect_key($p,array_flip(['sku','name','supplier','manufacturer','category','description','unit'])))) ?>" data-stock="<?= h($p['stock']) ?>" data-supplier="<?= h($p['supplier']) ?>" class="<?= $p['discount']>15?'discount':'' ?> <?= !$p['stock']?'empty':'' ?>">
<img src="images/<?= h(rawurlencode($p['photo'] ?: 'picture.png')) ?>" alt=""><div><h2><?php if ($admin): ?><a href="?page=product&amp;id=<?= h(rawurlencode($p['sku'])) ?>"><?= h($p['category'].' | '.$p['name']) ?></a><?php else: ?><?= h($p['category'].' | '.$p['name']) ?><?php endif ?></h2>
<p><?= h($p['description']) ?></p><p>Артикул <?= h($p['sku']) ?> · <?= h($p['manufacturer']) ?> · <?= h($p['supplier']) ?></p>
<p>Цена <?php if ($p['discount']): ?><del><?= h(number_format($p['price'],2,',',' ')) ?> ₽</del> <?php endif ?>
<?= h(number_format($p['price']*(1-$p['discount']/100),2,',',' ')) ?> ₽ · Остаток <?= h($p['stock'].' '.$p['unit']) ?></p></div><strong><?= h($p['discount']) ?>%</strong></article>
<?php endforeach ?></div><p id="no-results" hidden>Товары не найдены.</p>
<script src="filters.js"></script>
<?php elseif ($page === 'orders'): ?>
<nav><a href="?page=products">Товары</a><?php if ($admin): ?> <a href="?page=order">Добавить заказ</a><?php endif ?></nav>
<?php foreach(rows("SELECT o.*,s.name status,p.address,u.name customer,(SELECT group_concat(sku||' × '||quantity,', ') FROM order_items WHERE order_id=o.id) items FROM orders o JOIN statuses s ON s.id=o.status_id JOIN pickup p ON p.id=o.pickup_id JOIN users u ON u.id=o.user_id ORDER BY o.id") as $o): ?>
<article><div><h2><?php if ($admin): ?><a href="?page=order&amp;id=<?= h($o['id']) ?>">Заказ № <?= h($o['id']) ?></a><?php else: ?>Заказ № <?= h($o['id']) ?><?php endif ?></h2>
<p><?= h($o['items']) ?> · <?= h($o['status']) ?></p><p><?= h($o['address']) ?> · <?= h($o['customer']) ?></p>
<p>Дата заказа <?= h($o['ordered']) ?> · Дата выдачи <?= h($o['delivery']) ?></p></div></article>
<?php endforeach ?>
<?php elseif (isset($editing[$page])): ?>
<?php [$table,$key,$fields]=$editing[$page]; $value=$id!=='' ? rows("SELECT * FROM $table WHERE $key=?",[$id])[0]??null : []; if ($value===null) { http_response_code(404); exit('Запись не найдена.'); } ?>
<nav><a href="?page=<?= $page==='product'?'products':'orders' ?>">Назад к списку</a></nav>
<form method="post" class="editor" enctype="multipart/form-data"><input type="hidden" name="csrf" value="<?= h($token) ?>">
<?php foreach ($fields as $field=>[$label,$kind]): ?><label><?= h($label) ?>
<?php if(in_array($kind,['text','number','date'],true)): ?>
<input name="<?= h($field) ?>" type="<?= h($kind) ?>" value="<?= h($_POST[$field]??$value[$field]??'') ?>" <?= $field==='sku' && $id!==''?'readonly':'' ?> <?= $kind==='number'?'min="0" step="'.($field==='price'?'0.01':'1').'"':'' ?> required>
<?php else: ?><select name="<?= h($field) ?>" required>
<?php $labelColumn=$kind==='pickup'?'address':'name'; foreach(rows("SELECT id,$labelColumn label FROM $kind ORDER BY id") as $option): ?>
<option value="<?= h($option['id']) ?>" <?= (string)($_POST[$field]??$value[$field]??'')===(string)$option['id']?'selected':'' ?>><?= h($option['label']) ?></option><?php endforeach ?>
</select><?php endif ?></label><?php endforeach ?>
<?php if ($page==='order'): $parts=rows('SELECT sku,quantity FROM order_items WHERE order_id=?',[$id]); ?>
<label>Позиции (артикул:количество через запятую)<input name="items" required value="<?= h($_POST['items']??implode(', ',array_map(fn($p)=>$p['sku'].':'.$p['quantity'],$parts))) ?>"></label>
<?php else: ?><img class="preview" src="images/<?= h(rawurlencode($value['photo']??'picture.png')) ?>" alt="Фото товара"><label>Фото до 300 × 200 пикселей<input type="file" name="photo" accept="image/png,image/jpeg"></label><?php endif ?>
<div><button name="action" value="save">Сохранить</button>
<?php if($id!==''): ?><button name="action" value="delete" formnovalidate onclick="return confirm('Удалить запись?')">Удалить</button><?php endif ?></div></form>
<?php endif ?></main></body></html>
