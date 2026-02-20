<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息（登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];
//echo "管理员的级别是：".$admin_info['adminType'];

//判断管理员是否是1级管理员
if ($admin_info['adminType'] != 1) {
	//非1级管理员登录此页面，则直接退到logout.php并销毁session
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
    <title>一级管理员控制面板</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    
    <!-- 配置Tailwind自定义颜色和字体 -->
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        secondary: '#36CFC9',
                        accent: '#722ED1',
                        neutral: '#1F2937',
                        'neutral-light': '#F5F7FA',
                    },
                    fontFamily: {
                        inter: ['Inter', 'system-ui', 'sans-serif'],
                    },
                }
            }
        }
    </script>
    
    <style type="text/tailwindcss">
        @layer utilities {
            .content-auto {
                content-visibility: auto;
            }
            .card-shadow {
                box-shadow: 0 4px 20px rgba(0, 0, 0, 0.08);
            }
            .hover-lift {
                transition: transform 0.3s ease, box-shadow 0.3s ease;
            }
            .hover-lift:hover {
                transform: translateY(-5px);
                box-shadow: 0 10px 25px rgba(22, 93, 255, 0.15);
            }
        }
    </style>
</head>
<body class="font-inter bg-gray-50 text-neutral min-h-screen flex flex-col">
    <!-- 顶部导航栏 -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧Logo和标题 -->
                <div class="flex items-center">
                    <div class="flex-shrink-0 flex items-center">
                        <i class="fa fa-shield text-primary text-2xl mr-3"></i>
                        <span class="text-xl font-semibold text-neutral">管理员系统</span>
                    </div>
                </div>
                
                <!-- 右侧用户信息和退出 -->
                <div class="flex items-center space-x-4">
                    <div class="hidden md:block text-right">
                        <p class="text-sm font-medium text-gray-700">一级管理员</p>
                        <p class="text-xs text-gray-500"><?php echo htmlspecialchars($admin_info['adminName']); ?></p>
                    </div>
                    <div class="relative">
                        <button class="flex text-sm rounded-full focus:outline-none focus:ring-2 focus:ring-primary">
                            <img class="h-8 w-8 rounded-full object-cover" src="https://picsum.photos/200/200?random=1" alt="管理员头像">
                        </button>
                    </div>
                    <a href="../logout.php?action=logout" class="text-gray-500 hover:text-primary transition-colors">
                        <i class="fa fa-sign-out"></i>
                        <span class="hidden md:inline ml-1">退出</span>
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- 主内容区 -->
    <main class="flex-grow pt-24 pb-12 px-4 md:px-6">
        <div class="container mx-auto">
            <!-- 页面标题和信息 -->
            <div class="mb-8">
                <h1 class="text-[clamp(1.5rem,3vw,2.5rem)] font-bold text-neutral mb-2">欢迎回来，<?php echo htmlspecialchars($admin_info['adminName']); ?></h1>
                <p class="text-gray-500">上次登录: <?php echo "上次登录：" . htmlspecialchars($_SESSION['last_login'] ?? '未知'); ?></p>
            </div>
            
            <!-- 管理模块卡片网格：新增“管理员类型管理”模块并放在第一个位置 -->
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-6">
                <!-- 1. 新增：管理员类型管理模块（放在第一个） -->
                <a href="admin_type.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-user-tag text-blue-500 text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">管理员类型管理</h3>
                        <p class="text-gray-500 text-sm">管理所有管理员类型的分类与属性</p>
                    </div>
                </a>

                <!-- 2. 原管理员管理模块（顺延到第二个） -->
                <a href="admin1_management.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-primary/10 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-users text-primary text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">管理员管理</h3>
                        <p class="text-gray-500 text-sm">管理所有大于1级的管理员账号</p>
                    </div>
                </a>
                
                <!-- 3. 原校区管理模块（顺延到第三个） -->
                <a href="admin1_campus_management.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-secondary/10 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-building text-secondary text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">校区管理</h3>
                        <p class="text-gray-500 text-sm">管理所有校区信息及配置</p>
                    </div>
                </a>
               
                <!-- 4. 原学科管理模块（顺延到第四个） -->
                <a href="subject_info.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-orange-100 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-book text-orange-500 text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">学科管理</h3>
                        <p class="text-gray-500 text-sm">管理所有学科相关信息</p>
                    </div>
                </a>
                
				<!-- 4. 版本管理模块（顺延到第5个） -->
                <a href="textbook_version_info.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-orange-100 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-book text-orange-500 text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">教科书版本管理</h3>
                        <p class="text-gray-500 text-sm">添加、删除、修改版本信息</p>
                    </div>
                </a>
				
                <!-- 5. 原年级表管理模块（顺延到第6个） -->
                <a href="grade_info.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-accent/10 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-graduation-cap text-accent text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">年级管理</h3>
                        <p class="text-gray-500 text-sm">管理各年级信息及设置</p>
                    </div>
                </a>
				
                <!-- 6. 原任务类型管理模块（顺延到第7个） -->
                <a href="tasks_type.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-tags text-purple-500 text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">任务类型管理</h3>
                        <p class="text-gray-500 text-sm">管理各类任务的分类与属性</p>
                    </div>
                </a>
                
                <!-- 7. 原公共任务信息管理模块（顺延到第8个） -->
                <a href="tasks_info.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-tasks text-green-500 text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">公共任务管理</h3>
                        <p class="text-gray-500 text-sm">管理敦成书院(campusId=1)的公共任务</p>
                    </div>
                </a>
                
                <!-- 8. 原公共班次时间表管理（顺延到第9个） -->
                <a href="class_time.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-clock-o text-red-500 text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">公共班次时间管理</h3>
                        <p class="text-gray-500 text-sm">管理敦成书院(campusId=1)的班次时间</p>
                    </div>
                </a>
				
				<!-- 基础设置模块9：学生训练方式管理 -->
				<a href="training_style.php" class="block">
					<div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
						<div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
							<i class="fa fa-cogs text-accent text-xl"></i>
						</div>
						<h3 class="text-lg font-semibold mb-2">训练方式管理</h3>
						<p class="text-gray-500 text-sm">添加/编辑训练工具与方法</p>
					</div>
				</a>
				
				<!-- 基础设置模块10：试卷库管理 -->
				<a href="../public/test_paper_database.php" class="block">
					<div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
						<div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
							<i class="fa fa-file text-accent text-xl"></i>
						</div>
						<h3 class="text-lg font-semibold mb-2">试卷库</h3>
						<p class="text-gray-500 text-sm">查找需要的试卷，添加试卷</p>
					</div>
				</a>
				
                <!-- 基础设置模块11：各类型的阶段管理 -->
                <a href="../remember_tools/stage_info.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-step-forward text-accent text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">各类型的阶段管理</h3>
                        <p class="text-gray-500 text-sm">设置各类型的阶段</p>
                    </div>
                </a>

                <!-- 基础设置模块12：单词书管理 -->
                <a href="../remember_tools/public_word_book.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-indigo-100 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-bookmark text-indigo-500 text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">单词书管理</h3>
                        <p class="text-gray-500 text-sm">管理公共单词表，支持增删改查操作</p>
                    </div>
                </a>

                <!-- 基础设置模块13：单词阶段关联管理 -->
                <a href="../remember_tools/public_word_stage_relation.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-indigo-100 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-link text-indigo-500 text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">单词阶段关联</h3>
                        <p class="text-gray-500 text-sm">管理公共单词与阶段的关联关系，支持增删改查操作</p>
                    </div>
                </a>
                
                <!-- 基础设置模块14：背诵类型管理 -->
                <a href="../remember_tools/recite_type.php" class="block">
                    <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                        <div class="w-12 h-12 bg-indigo-100 rounded-lg flex items-center justify-center mb-4">
                            <i class="fa fa-book text-indigo-500 text-xl"></i>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">背诵类型管理</h3>
                        <p class="text-gray-500 text-sm">管理背诵类型信息（如英语单词/考研政治背诵等），支持增删改查操作</p>
                    </div>
                </a>

				<!-- 学习园地2：查看并使用百问百答系统 -->
				<a href="../public/qa100.php" class="block">
					<div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
						<div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
							<i class="fa fa-question-circle text-accent text-xl"></i>
						</div>
						<h3 class="text-lg font-semibold mb-2">百问百答系统</h3>
						<p class="text-gray-500 text-sm">查看常见问题解答，辅助教学</p>
					</div>
				</a>

                
				
            </div>
        </div>
    </main>

    <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
            <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <!-- JavaScript -->
    <script>
        // 页面加载动画
        document.addEventListener('DOMContentLoaded', function() {
            const cards = document.querySelectorAll('.hover-lift');
            
            // 为每个卡片添加延迟出现的动画效果（新增模块也会参与动画）
            cards.forEach((card, index) => {
                setTimeout(() => {
                    card.style.opacity = '1';
                    card.style.transform = 'translateY(0)';
                }, 100 * index);
            });
        });
    </script>
</body>
</html>