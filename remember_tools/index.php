<?php
session_start();

// 区分管理员/学员登录状态
$isAdminLoggedIn = isset($_SESSION['admin_info']);
$isParticipateLoggedIn = isset($_SESSION['participate_info']);
$loginError = isset($_GET['login_error']) ? urldecode($_GET['login_error']) : '';

// 管理员信息（已登录时）
$currentAdminType = 0;
$adminName = '';
$dashboardUrl = '';
if ($isAdminLoggedIn) {
    $admin_info = $_SESSION['admin_info'];
    $currentAdminType = $admin_info['adminType'];
    $adminName = $admin_info['adminName'];
    $dashboardUrl = "../admin{$currentAdminType}/admin{$currentAdminType}_dashboard.php";
}

// 学员信息（已登录时）
$participateName = '';
$participateDashboardUrl = 'participate_dashboard.php';
if ($isParticipateLoggedIn) {
    $participate_info = $_SESSION['participate_info'];
    $participateName = $participate_info['nickName'] ?: $participate_info['loginName'];
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="stylesheet" href="../mystyle.css">
    <title>敦成书院 - 默写工具</title>
</head>
<body>
    <!-- 顶部导航（完全复用mystyle.css的header样式） -->
    <div class="header">
        <?php if ($isAdminLoggedIn): ?>
            <a href="<?php echo $dashboardUrl; ?>">返回控制台</a>
            <span>敦成书院 - 默写工具</span>
            <span class="admin-info"><?php echo htmlspecialchars($adminName); ?>（<?php echo $currentAdminType; ?>级）</span>
        <?php elseif ($isParticipateLoggedIn): ?>
            <a href="<?php echo $participateDashboardUrl; ?>">返回我的控制台</a>
            <span>敦成书院 - 默写工具</span>
            <span class="admin-info"><?php echo htmlspecialchars($participateName); ?>（学习者）</span>
        <?php else: ?>
            <a href="javascript:void(0);">首页</a>
            <span>敦成书院 - 默写工具</span>
            <span class="admin-info">未登录状态</span>
        <?php endif; ?>
        <a href="../logout.php" style="float: right; margin-left: 15px;">退出登录</a>
    </div>

    <!-- 主内容区（复用mystyle.css的main基础样式，补充专属类名） -->
    <div class="main main-index">
        <!-- 登录错误提示（完全复用mystyle.css的message样式） -->
        <?php if ($loginError): ?>
            <div class="message message-error">
                <?php echo htmlspecialchars($loginError); ?>
            </div>
        <?php endif; ?>
        
        <h1 class="index-title">欢迎使用敦成书院出品的默写工具</h1>
        <p class="index-desc">高效背诵、智能默写，助力英语、政治等需要背诵科目的学习<br>支持多类别背诵管理，自定义背诵阶段和数量</p>
        
        <div class="btn-group">
            <?php if ($isAdminLoggedIn): ?>
                <a href="<?php echo $dashboardUrl; ?>" class="btn btn-primary index-btn">进入管理员控制台</a>
            <?php elseif ($isParticipateLoggedIn): ?>
                <a href="<?php echo $participateDashboardUrl; ?>" class="btn btn-primary index-btn">进入我的学习</a>
            <?php else: ?>
                <button class="btn btn-primary index-btn" onclick="openParticipateLoginModal()">学习者登录</button>
                <a href="../admin_login.php" class="btn index-btn">管理员登录</a>
            <?php endif; ?>
        </div>
    </div>

    <!-- 学习者登录弹窗（完全复用mystyle.css的modal样式） -->
    <div class="modal-backdrop" id="participateLoginModal">
        <div class="modal">
            <div class="modal-header">
                <div class="modal-title">学习者登录</div>
                <div class="modal-close" onclick="closeParticipateLoginModal()">&times;</div>
            </div>
            <div class="modal-body">
                <form id="participateLoginForm" method="post" action="participate_login_process.php">
                    <input type="hidden" name="id" id="loginId">
                    <div class="form-row">
                        <div class="form-item">
                            <label for="participateLoginName">登录名 <span style="color: var(--error-color);">*</span></label>
                            <input type="text" id="participateLoginName" name="loginName" required placeholder="请输入您的登录名">
                        </div>
                        <div class="form-item">
                            <label for="participateLoginPwd">密码 <span style="color: var(--error-color);">*</span></label>
                            <input type="password" id="participateLoginPwd" name="password" required placeholder="请输入您的密码">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-item">
                            <label for="rememberMe">
                                <input type="checkbox" id="rememberMe" name="rememberMe" value="1"> 记住我（7天内免登录）
                            </label>
                        </div>
                    </div>
                </form>
            </div>
            <div class="modal-footer">
                <button class="btn" onclick="closeParticipateLoginModal()">取消</button>
                <button class="btn btn-primary" onclick="document.getElementById('participateLoginForm').submit()">登录</button>
            </div>
        </div>
    </div>

    <!-- 页脚（完全复用mystyle.css的footer样式） -->
    <div class="footer">
        <?php include '../public/copyright.php'; ?>
    </div>

    <script>
        document.addEventListener('DOMContentLoaded', function() {
            const loginModal = document.getElementById('participateLoginModal');
            const body = document.body;

            // 初始化：隐藏登录弹窗
            loginModal.style.display = 'none';

            // 打开登录弹窗
            window.openParticipateLoginModal = function() {
                loginModal.style.display = 'flex';
                body.classList.add('modal-open');
                // 重置表单
                document.getElementById('participateLoginForm').reset();
            }

            // 关闭登录弹窗
            window.closeParticipateLoginModal = function() {
                loginModal.style.display = 'none';
                body.classList.remove('modal-open');
            }

            // 点击遮罩层关闭弹窗
            loginModal.addEventListener('click', function(e) {
                if (e.target === this) {
                    closeParticipateLoginModal();
                }
            });

            // ESC键关闭弹窗
            document.addEventListener('keydown', function(e) {
                if (e.key === 'Escape' && loginModal.style.display === 'flex') {
                    closeParticipateLoginModal();
                }
            });

            // 自动隐藏错误提示（复用mystyle.css的message样式逻辑）
            const errorMsg = document.querySelector('.message-error');
            if (errorMsg) {
                setTimeout(() => {
                    errorMsg.style.transition = 'opacity 0.5s';
                    errorMsg.style.opacity = '0';
                    setTimeout(() => errorMsg.remove(), 500);
                }, 3000);
            }
        });
    </script>
</body>
</html>