<?php
// 启动Session
session_start();

// 1. 清除所有Session变量
session_unset();

// 2. 彻底销毁Session（删除服务器端Session文件）
session_destroy();

// 3. 清除客户端可能残留的Session Cookie
if (ini_get("session.use_cookies")) {
    $params = session_get_cookie_params();
    setcookie(
        session_name(),
        '',
        time() - 42000,
        $params["path"],
        $params["domain"],
        $params["secure"],
        $params["httponly"]
    );
}

// 4. 重定向到根目录下的login.php（因两者在同一目录）
header("Location: login.php");
exit();
?>
