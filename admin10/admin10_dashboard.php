<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息（登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];

//判断管理员是否是10级管理员
if ($admin_info['adminType'] != 10) {
    //非10级管理员登录此页面，则直接退到logout.php并销毁session
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>10级管理员（校区负责人）控制面板</title>
    <!-- 引入Tailwind CSS -->
    <link rel="stylesheet" href="../tailwind.min.css">
    <link href="../font-awesome-4.7.0/css/font-awesome.min.css" rel="stylesheet">
    <!-- 引入Inter字体 -->
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    
    <!-- 自定义Tailwind配置和样式 -->
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#1e40af',      // 主色：深蓝
                        accent: '#9333ea',       // 强调色：紫色
                        important: '#dc2626',    // 重要模块色：红色
                        'secondary-important': '#f59e0b', // 次重要模块色：黄色
                        neutral: '#1f2937',      // 中性文本色（黑色/深灰）
                    },
                    fontFamily: {
                        inter: ['Inter', 'system-ui', 'sans-serif'],
                    },
                    boxShadow: {
                        'card': '0 2px 8px 0 rgba(0, 0, 0, 0.06)',
                        'card-hover': '0 8px 24px 0 rgba(0, 0, 0, 0.12)',
                    }
                },
            }
        }
    </script>
    
    <style type="text/tailwindcss">
        @layer base {
            body {
                @apply font-inter bg-gray-50 text-neutral min-h-screen;
            }
            /* 修复fixed页脚导致的内容遮挡 */
            main {
                @apply pb-20; /* 给页脚留出空间 */
            }
            /* 强制移除所有a标签的下划线（覆盖所有状态） */
            a,
            a:hover,
            a:active,
            a:visited,
            a:focus {
                text-decoration: none !important;
                border-bottom: none !important;
                color: inherit !important; /* 新增：让a标签继承父元素颜色，避免链接默认蓝色 */
            }
        }
        
        @layer utilities {
            /* 卡片悬浮提升效果 */
            .hover-lift {
                @apply transition-all duration-300 hover:shadow-card-hover hover:-translate-y-1 opacity-0;
            }
            /* 卡片默认阴影 */
            .card-shadow {
                @apply shadow-card;
            }
            /* 卡片显示动画 */
            .hover-lift.visible {
                @apply opacity-100;
            }
            /* 统一卡片高度 */
            .card-full-height {
                @apply flex flex-col h-full;
            }
            /* 卡片主标题样式（加重字体+黑色） */
            .card-title {
                @apply text-lg font-extrabold text-neutral mb-2 !important; /* 强制指定黑色，防止被覆盖 */
            }
        }
    </style>
    <!-- 额外的备用样式（防止Tailwind失效） -->
    <style>
        /* 直接写原生CSS，确保百分百生效 */
        a {
            text-decoration: none !important;
            color: inherit !important; /* 确保链接不显示默认蓝色 */
        }
        a:hover {
            text-decoration: none !important;
            color: inherit !important;
        }
        /* 兜底的卡片标题样式：加粗+黑色 */
        .card-title {
            font-weight: 800 !important;
            color: #1f2937 !important; /* 对应neutral的色值，纯黑色系 */
        }
    </style>
</head>
<body class="flex flex-col">
    <!-- 顶部导航栏（优化样式） -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧Logo和标题（优化文字样式） -->
                <div class="flex items-center">
                    <div class="flex-shrink-0 flex items-center">
                        <i class="fa fa-shield text-primary text-2xl mr-3"></i>
                        <span class="text-xl font-semibold text-neutral">管理员系统</span>
                    </div>
                </div>
                
                <!-- 右侧用户信息和退出（优化文字层级） -->
                <div class="flex items-center space-x-4">
                    <div class="hidden md:block text-right">
                        <p class="text-sm font-medium text-gray-700">10级管理员（校区负责人）</p>
                        <p class="text-xs text-gray-500"><?php echo htmlspecialchars($admin_info['adminName']); ?></p>
                    </div>
                    <div class="relative">
                        <button class="flex text-sm rounded-full focus:outline-none focus:ring-2 focus:ring-primary">
                            <img class="h-8 w-8 rounded-full object-cover" src="https://picsum.photos/200/200?random=2" alt="管理员头像">
                        </button>
                    </div>
                    <a href="../logout.php?action=logout" class="text-gray-500 hover:text-primary transition-colors flex items-center">
                        <i class="fa fa-sign-out"></i>
                        <span class="hidden md:inline ml-1">退出</span>
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- 主内容区（优化布局和文字样式） -->
    <main class="flex-grow pt-24 px-4 md:px-6">
        <div class="container mx-auto">
            <!-- 页面标题和上次登录信息（优化文字层级） -->
            <div class="mb-8">
                <h1 class="text-3xl font-bold text-neutral mb-2">欢迎回来，<?php echo htmlspecialchars($admin_info['adminName']); ?></h1>
                <p class="text-sm text-gray-500">上次登录: <?php echo htmlspecialchars($_SESSION['last_login'] ?? '未知'); ?></p>
            </div>
            
            <!-- 第一板块：日常工作（优化标题和卡片样式） -->
            <section class="mb-12">
                <h2 class="text-xl font-semibold text-neutral mb-6 flex items-center">
                    <i class="fa fa-calendar-check-o text-primary mr-2"></i>
                    日常工作
                </h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-6">
                    <!-- 日常工作1：添加、修改、删除个人的任务 -->
                    <a href="../public/my_task_assignment.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-list-alt text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">个人任务管理</h3>
                                <p class="text-sm text-gray-500">执行个人工作任务</p>
                            </div>
                        </div>
                    </a>
                    <!-- 重要模块1：查看校区工作人员任务完成情况 -->
                    <a href="admin10_tasks_finish_view.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-tasks text-important text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">工作人员任务完成情况</h3>
                                <p class="text-sm text-gray-500">实时查看校区人员任务进度与详情</p>
                            </div>
                        </div>
                    </a>

                    <!-- 重要模块2：查看学生课时明细 -->
                    <a href="../public/class_hour.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-book text-important text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">学生课时数据查看</h3>
                                <p class="text-sm text-gray-500">查询学生或者伴学师的课时明细</p>
                            </div>
                        </div>
                    </a>
                    
                    <!-- 重要模块3：查看接送学生数据明细 -->
                    <a href="../public/student_pd.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-bar-chart text-important text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">接送学生数据查看</h3>
                                <p class="text-sm text-gray-500">查看伴学师接送学生的详细数据</p>
                            </div>
                        </div>
                    </a>

                    <!-- 次重要模块4：学生评语系统 -->
                    <a href="training_report_view.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-comment text-secondary-important text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">学生评语系统<span class="text-red-600">(未)</span></h3>
                                <p class="text-sm text-gray-500">查看、编辑学生训练评语</p>
                            </div>
                        </div>
                    </a>

                    <!-- 次重要模块5：学生日常状态管理 -->
                    <a href="students_status_view.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-user-circle text-secondary-important text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">学生日常状态管理<span class="text-red-600">(未)</span></h3>
                                <p class="text-sm text-gray-500">记录出勤、课堂表现等状态</p>
                            </div>
                        </div>
                    </a>

                    <!-- 次重要模块6：记录学生考试成绩 -->
                    <a href="../public/score_record.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-user-circle text-primary text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">学生成绩管理</h3>
                                <p class="text-sm text-gray-500">把学生每次成绩记录进去</p>
                            </div>
                        </div>
                    </a>

                    <!-- 次重要模块7：学生座位管理 -->
                    <a href="students_seat_view.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-table text-secondary-important text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">学生座位管理<span class="text-red-600">(未)</span></h3>
                                <p class="text-sm text-gray-500">查看、调整每周座位安排</p>
                            </div>
                        </div>
                    </a>

                    <!-- 普通模块8：学生接送情况查看 -->
                    <a href="../public/student_pd.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-car text-primary text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">学生接送录入查看</h3>
                                <p class="text-sm text-gray-500">确认接送记录与接送人信息</p>
                            </div>
                        </div>
                    </a>

                    <!-- 普通模块9：百问百答系统 -->
                    <a href="../public/qa100.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-question-circle text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">百问百答系统</h3>
                                <p class="text-sm text-gray-500">查看、管理常见问题解答</p>
                            </div>
                        </div>
                    </a>

                    <!-- 普通模块10：学习园地管理 -->
                    <a href="../learn_corner/learn_corner.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-newspaper-o text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">学习园地管理</h3>
                                <p class="text-sm text-gray-500">发布学习资源与内容维护</p>
                            </div>
                        </div>
                    </a>
                </div>
            </section>

            <!-- 第二板块：财务登记 -->
            <section class="mb-12">
                <h2 class="text-xl font-semibold text-neutral mb-6 flex items-center">
                    <i class="fa fa-money text-primary mr-2"></i>
                    财务登记
                </h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-6">
                    <!-- 财务模块1：每日杂费收支记录 -->
                    <a href="../public/income_expense.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-money text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">杂费收支记录</h3>
                                <p class="text-sm text-gray-500">录入每天除学费外的费用信息</p>
                            </div>
                        </div>
                    </a>
                    <!-- 财务模块2：按天收费录入 -->
                    <a href="../public/income_date.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-dollar text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">按天收费录入</h3>
                                <p class="text-sm text-gray-500">录入学生按天计费费用信息</p>
                            </div>
                        </div>
                    </a>

                    <!-- 财务模块3：按课时收费录入 -->
                    <a href="../public/income_time.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-clock-o text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">按课时收费录入</h3>
                                <p class="text-sm text-gray-500">录入学生按课时计费费用</p>
                            </div>
                        </div>
                    </a>
                    
                    <!-- 财务模块4：基本工资管理 -->
                    <a href="base_salary.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-credit-card text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">基本工资管理</h3>
                                <p class="text-sm text-gray-500">员工基本工资管理</p>
                            </div>
                        </div>
                    </a>
                    
                    <!-- 财务模块5：其他奖金管理 -->
                    <a href="other_bonus.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-credit-card text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">其他奖金管理</h3>
                                <p class="text-sm text-gray-500">员工其他奖金（处罚金）管理</p>
                            </div>
                        </div>
                    </a>

                    <!-- 财务模块6：收款方式管理 -->
                    <a href="payment_methods.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-credit-card text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">收款方式管理</h3>
                                <p class="text-sm text-gray-500">添加/编辑微信、支付宝等方式</p>
                            </div>
                        </div>
                    </a>

                    <!-- 财务模块7：收支类型管理 -->
                    <a href="payment_types.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-tags text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">收支类型管理</h3>
                                <p class="text-sm text-gray-500">定义收入、支出分类类型</p>
                            </div>
                        </div>
                    </a>

                    <!-- 财务模块8：费用核查 -->
                    <a href="admin10_financial_confirmation.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-check text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">费用核查专用模块</h3>
                                <p class="text-sm text-gray-500">查看当天款项，核对后点击确认留档</p>
                            </div>
                        </div>
                    </a>
                    
                    <!-- 财务模块9：教职员工费用查询 -->
                    <a href="../public/seek_salary.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-money text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">教职员工月薪查看</h3>
                                <p class="text-sm text-gray-500">查看教职员工的薪资福利</p>
                            </div>
                        </div>
                    </a>
                    
                    <!-- 财务模块10：学生费用情况查看 -->
                    <a href="student_remain_time.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-credit-card text-green-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">学生费用情况查看<span class="text-red-600">(未)</span></h3>
                                <p class="text-sm text-gray-500">查看剩余课时、缴费状态</p>
                            </div>
                        </div>
                    </a>
                    
                </div>
            </section>

            <!-- 第三板块：基础设置 -->
            <section class="mb-12">
                <h2 class="text-xl font-semibold text-neutral mb-6 flex items-center">
                    <i class="fa fa-cog text-primary mr-2"></i>
                    基础设置
                </h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-6">
                    <!-- 基础设置模块1：学生基本信息管理 -->
                    <a href="../public/student_info.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-child text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">学生基本信息管理</h3>
                                <p class="text-sm text-gray-500">添加/编辑学生档案信息</p>
                            </div>
                        </div>
                    </a>

                    <!-- 基础设置模块2：校区人员类型管理 -->
                    <a href="admin10_type.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-user-tag text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">校区人员类型管理</h3>
                                <p class="text-sm text-gray-500">定义人员类型及权限</p>
                            </div>
                        </div>
                    </a>

                    <!-- 基础设置模块3：校区人员管理 -->
                    <a href="../public/management.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-users text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">校区人员管理</h3>
                                <p class="text-sm text-gray-500">添加/修改工作人员信息</p>
                            </div>
                        </div>
                    </a>

                    <!-- 基础设置模块4：校区班次管理 -->
                    <a href="admin10_class_time.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-bell text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">校区班次管理</h3>
                                <p class="text-sm text-gray-500">设置上下课时间与班次</p>
                            </div>
                        </div>
                    </a>

                    <!-- 基础设置模块5：校区任务管理 -->
                    <a href="admin10_tasks_info.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-list-alt text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">校区任务管理</h3>
                                <p class="text-sm text-gray-500">添加/删除任务模板</p>
                            </div>
                        </div>
                    </a>

                    <!-- 基础设置模块6：任务分配 -->
                    <a href="admin10_task_assignment.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-share-alt text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">任务分配</h3>
                                <p class="text-sm text-gray-500">将任务分配给具体人员</p>
                            </div>
                        </div>
                    </a>

                    <!-- 基础设置模块7：教室管理 -->
                    <a href="admin10_classroom_info.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-building text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">教室管理</h3>
                                <p class="text-sm text-gray-500">添加/编辑教室名称与用途</p>
                            </div>
                        </div>
                    </a>

                    <!-- 基础设置模块8：教室座位数设置 -->
                    <a href="admin10_classroom_seat.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-th text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">教室座位数设置</h3>
                                <p class="text-sm text-gray-500">设定每个教室最大座位数</p>
                            </div>
                        </div>
                    </a>
                    
                    
                    <!-- 基础设置模块9：试卷库管理 -->
                    <a href="../public/test_paper_database.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-file text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">试卷库</h3>
                                <p class="text-sm text-gray-500">查找需要的试卷，添加试卷</p>
                            </div>
                        </div>
                    </a>
                    
                    <!-- 学习园地1：英语单词默写下载 -->
                    <a href="../English_words_remember/English_words_remember.html" class="block" target="_blank">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-book text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">英语单词默写表单下载</h3>
                                <p class="text-sm text-gray-500">包含中译英和英译中两种</p>
                            </div>
                        </div>
                    </a>
            
                    <!-- 基础设置模块10：其他活动费用设置 -->
                    <a href="admin10_other_fee.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-bookmark text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">各种活动费用设置</h3>
                                <p class="text-sm text-gray-500">例如：接学生、送学生</p>
                            </div>
                        </div>
                    </a>
                    
                    <!-- 基础设置模块11：伴学师学习园地类型管理 -->
                    <a href="learn_style.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-bell text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">伴学师学习园地类型管理</h3>
                                <p class="text-sm text-gray-500">学习如何带娃、管理、销售</p>
                            </div>
                        </div>
                    </a>
                    
                    <!-- 基础设置模块12：文档工具 -->
                    <a href="../document_tools/document_tools.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-file text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">文档工具</h3>
                                <p class="text-sm text-gray-500">校区专用，可以查看或者下载打印</p>
                            </div>
                        </div>
                    </a>
                    
                    <!-- 基础设置模块13：校长每日工作手册 -->
                    <a href="admin10.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-bookmark text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">校长必读</h3>
                                <p class="text-sm text-gray-500">常思之，常从之</p>
                            </div>
                        </div>
                    </a>
                    
                    <!-- 各类型的阶段管理 -->
                    <a href="../remember_tools/stage_info.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-step-forward text-accent text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">各类型阶段管理</h3>设置各类型的阶段</p>
                            </div>
                        </div>
                    </a>

                    <!-- 基础设置模块12：单词书管理 -->
                    <a href="../remember_tools/public_word_book.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-bookmark text-indigo-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">单词书管理</h3>
                                <p class="text-sm text-gray-500">管理公共单词表，支持增删改查操作</p>
                            </div>
                        </div>
                    </a>

                    <!-- 基础设置模块13：单词阶段关联管理 -->
                    <a href="../remember_tools/public_word_stage_relation.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-link text-indigo-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">单词阶段关联</h3>
                                <p class="text-sm text-gray-500">管理公共单词与阶段的关联关系</p>
                            </div>
                        </div>
                    </a>

                    <!-- 基础设置模块14：参与背诵者的基本信息管理 -->
                    <a href="../remember_tools/participate_info.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
                            <div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-user text-indigo-500 text-xl"></i>
                            </div>
                            <div class="flex-grow">
                                <h3 class="card-title">背诵者基本信息管理</h3>
                                <p class="text-sm text-gray-500">管理参与单词背诵的用户基本信息</p>
                            </div>
                        </div>
                    </a>
				
					<!-- 基础设置模块15：管理学习者背诵类别 -->
					<a href="../remember_tools/participate_config.php" class="block">
						<div class="bg-white rounded-xl p-6 card-shadow hover-lift card-full-height">
							<div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center mb-4">
								<i class="fa fa-list-alt text-indigo-500 text-xl"></i>
							</div>
							<div class="flex-grow">
								<h3 class="card-title">学习者背诵类别管理</h3>
								<p class="text-sm text-gray-500">管理学习者的背诵参数配置及类别设置</p>
							</div>
						</div>
					</a>
                    
                </div>
            </section>
        </div>
    </main>
    <br><br><br><br>
    <!-- 页脚（修复遮挡问题） -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0 z-20">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
           <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <!-- JavaScript（优化加载动画） -->
    <script>
        // 页面加载动画：卡片延迟显示
        document.addEventListener('DOMContentLoaded', function() {
            const cards = document.querySelectorAll('.hover-lift');
            
            // 为每个卡片添加延迟显示效果，保持视觉流畅
            cards.forEach((card, index) => {
                setTimeout(() => {
                    card.classList.add('visible');
                }, 50 * index); // 缩短延迟，提升加载体验
            });
        });
    </script>
</body>
</html>