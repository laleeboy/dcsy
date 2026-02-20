<?php
session_start();

// 权限验证-是否已经登录,如果没有登录去登录页面登录 
if (!isset($_SESSION['admin_info'])) {
    header("Location: login.php");
    exit();
}

//获取管理员的信息（登录的时候会将管理员信息写入$_SESSION['admin_info']中）
$admin_info = $_SESSION['admin_info'];

//判断管理员是否是11级管理员
if ($admin_info['adminType'] != 11) {
	//非11级管理员登录此页面，则直接退到logout.php并销毁session
    echo "<script>alert('您没有权限访问此页面'); window.location.href='../logout.php';</script>";
    exit();
}

// 引入数据库连接文件（使用mysqli连接）
include '../db_connection.php';

// 获取当前校区名称（若有校区关联）
$campusName = '未关联校区';
if (isset($admin_info['campusId']) && $admin_info['campusId'] > 0) {
    $stmt = $conn->prepare("SELECT campusName FROM campus_info WHERE id = ? LIMIT 1");
    $stmt->bind_param("i", $admin_info['campusId']);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($result->num_rows > 0) {
        $campusData = $result->fetch_assoc();
        $campusName = $campusData['campusName'];
    }
    $stmt->close();
}

$conn->close();
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>11级管理员（伴学师）控制面板</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    
    <!-- Tailwind配置（同步管理员系统统一风格） -->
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
                        important: '#E53935', // 重要模块颜色
                        secondary-important: '#F57C00' // 次重要模块颜色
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
                opacity: 0;
                transform: translateY(10px);
            }
            .hover-lift.visible {
                opacity: 1;
                transform: translateY(0);
            }
        }
    </style>
</head>
<body class="font-inter bg-gray-50 text-neutral min-h-screen flex flex-col">
    <!-- 顶部导航栏（统一管理员系统样式） -->
    <header class="bg-white shadow-sm fixed top-0 left-0 right-0 z-30">
        <div class="container mx-auto px-4">
            <div class="flex items-center justify-between h-16">
                <!-- 左侧Logo和标题 -->
                <div class="flex items-center">
                    <div class="flex-shrink-0 flex items-center">
                        <i class="fa fa-shield text-primary text-2xl mr-3"></i>
                        <span class="text-xl font-semibold text-neutral">管理员系统</span>
                    </div>
                    <!-- 面包屑导航（仅桌面端显示） -->
                    <div class="ml-6 hidden md:flex items-center text-sm">
                        <span class="text-gray-500">控制面板</span>
                        <i class="fa fa-angle-right text-gray-400 mx-2"></i>
                        <span class="text-primary">11级管理员（伴学师）</span>
                    </div>
                </div>
                
                <!-- 右侧用户信息和退出 -->
                <div class="flex items-center space-x-4">
                    <div class="hidden md:block text-right">
                        <p class="text-sm font-medium text-gray-700">11级管理员（伴学师）</p>
                        <p class="text-xs text-gray-500"><?php echo htmlspecialchars($admin_info['adminName']); ?> | <?php echo htmlspecialchars($campusName); ?></p>
                    </div>
                    <div class="relative">
                        <button class="flex text-sm rounded-full focus:outline-none focus:ring-2 focus:ring-primary">
                            <img class="h-8 w-8 rounded-full object-cover" src="https://picsum.photos/200/200?random=2" alt="管理员头像">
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

    <!-- 主内容区（分三大板块布局） -->
    <main class="flex-grow pt-24 pb-12 px-4 md:px-6">
        <div class="container mx-auto">
            <!-- 页面标题和上次登录信息 -->
            <div class="mb-8 hover-lift">
                <h1 class="text-[clamp(1.5rem,3vw,2.5rem)] font-bold text-neutral mb-2">欢迎回来，<?php echo htmlspecialchars($admin_info['adminName']); ?></h1>
                <p class="text-gray-500">上次登录: <?php echo htmlspecialchars($_SESSION['last_login'] ?? '未知'); ?> | 所属校区: <?php echo htmlspecialchars($campusName); ?></p>
            </div>
            
            <!-- 第一板块：日常工作 -->
            <section class="mb-12">
                <h2 class="text-xl font-semibold mb-6 flex items-center">
                    <i class="fa fa-calendar-check-o text-primary mr-2"></i>
                    日常工作
                </h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
					<!-- 日常工作1：添加、修改、删除个人的任务 -->
                    <a href="../public/my_task_assignment.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-list-alt text-accent text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">个人任务管理</h3>
                            <p class="text-gray-500 text-sm">执行个人工作任务</p>
                        </div>
                    </a>

                    <!-- 日常工作2：课时录入 -->
                    <a href="../public/class_hour.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-clock-o text-green-500 text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">已学习课时录入</h3>
                            <p class="text-gray-500 text-sm">记录学生实际上课课时数据</p>
                        </div>
                    </a>

                    <!-- 日常工作3：接送录入 -->
                    <a href="../public/student_pd.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-orange-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-car text-secondary-important text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">接送学生录入</h3>
                            <p class="text-gray-500 text-sm">登记学生接送记录及相关费用</p>
                        </div>
                    </a>
					
					<!-- 日常工作4：管理学生的基本信息 -->
                    <a href="../public/student_info.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-user-circle text-primary text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">学生基本信息管理</h3>
                            <p class="text-gray-500 text-sm">查看、维护所负责学生的基础档案</p>
                        </div>
                    </a>
					
					<!-- 日常工作5：记录学生考试成绩 -->
                    <a href="../public/score_record.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-user-circle text-primary text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">学生成绩管理</h3>
                            <p class="text-gray-500 text-sm">把学生每次成绩记录进去</p>
                        </div>
                    </a>
					
					<!-- 基础设置模块3：校区人员管理 -->
                    <a href="../public/management.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-users text-accent text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">个人信息</h3>
                            <p class="text-gray-500 text-sm">修改自己的信息和密码</p>
                        </div>
                    </a>
					
                </div>
            </section>

            <!-- 第二板块：收费管理 -->
            <section class="mb-12">
                <h2 class="text-xl font-semibold mb-6 flex items-center">
                    <i class="fa fa-money text-primary mr-2"></i>
                    财务管理
                </h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
                    <!-- 收费管理1：按天收费录入 -->
                    <a href="../public/reimbursement.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-home text-green-500 text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">报销录入</h3>
                            <p class="text-gray-500 text-sm">录入报销信息，次月发到工资里</p>
                        </div>
                    </a>
					
					<!-- 收费管理2：按天收费录入 -->
                    <a href="../public/income_date.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-user text-green-500 text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">按天收费录入</h3>
                            <p class="text-gray-500 text-sm">录入学生按天计费的费用信息</p>
                        </div>
                    </a>

                    <!-- 收费管理3：按课时收费录入 -->
                    <a href="../public/income_time.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-hourglass-half text-green-500 text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">按课时收费录入</h3>
                            <p class="text-gray-500 text-sm">录入学生按课时计费的费用</p>
                        </div>
                    </a>
					
					 <!-- 收费管理4：查看我的收入 -->
                    <a href="../public/seek_salary.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-hourglass-half text-green-500 text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">查看我的收入</h3>
                            <p class="text-gray-500 text-sm">核查自己的收入，有问题向校长提出</p>
                        </div>
                    </a>

                    <!-- 收费管理5：查看每个学生课时情况 -->
                    <a href="student_remain_time.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-cog text-green-500 text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">学生课时情况查看<font color="red">（未）</font></h3>
                            <p class="text-gray-500 text-sm">查看学生剩余课时及缴费状态</p>
                        </div>
                    </a>
                </div>
            </section>

            <!-- 第三板块：学习园地 -->
            <section class="mb-12">
                <h2 class="text-xl font-semibold mb-6 flex items-center">
                    <i class="fa fa-book text-primary mr-2"></i>
                    学习园地
                </h2>
                <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-6">
                    <!-- 学习园地1：英语单词默写下载 -->
                    <a href="../English_words_remember/English_words_remember.html" class="block" target="_blank">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-book text-accent text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">英语单词默写表单下载</h3>
                            <p class="text-gray-500 text-sm">英语单词默写表单下载包含中译英和英译中两种</p>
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

                    <!-- 学习园地3：管理本校的学习园地 -->
                    <a href="../learn_corner/learn_corner.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-newspaper-o text-accent text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">学习园地管理</h3>
                            <p class="text-gray-500 text-sm">发布、维护校区学习资源内容</p>
                        </div>
                    </a>
					
					<!-- 基础设置模块9：试卷库管理 -->
					<a href="../public/test_paper_database.php" class="block">
						<div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
							<div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
								<i class="fa fa-file text-accent text-xl"></i>
							</div>
							<h3 class="text-lg font-semibold mb-2">试卷库</h3>
							<p class="text-gray-500 text-sm">查找需要的试卷，添加试卷</p>
						</div>
					</a>
					
					<!-- 基础设置模块10：文档工具 -->
					<a href="../document_tools/document_tools.php" class="block">
						<div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
							<div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
								<i class="fa fa-file text-accent text-xl"></i>
							</div>
							<h3 class="text-lg font-semibold mb-2">文档工具</h3>
							<p class="text-gray-500 text-sm">校区专用文档工具，可以查看或者下载打印</p>
						</div>
					</a>

                    <!-- 基础设置模块11：单词记忆的阶段管理 -->
                    <a href="../remember_tools/stage_info.php" class="block">
                        <div class="bg-white rounded-xl p-6 card-shadow hover-lift h-full">
                            <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                                <i class="fa fa-step-forward text-accent text-xl"></i>
                            </div>
                            <h3 class="text-lg font-semibold mb-2">单词记忆的阶段管理</h3>
                            <p class="text-gray-500 text-sm">设置单词记忆的阶段、难度与进度</p>
                        </div>
                    </a>
					
                </div>
            </section>
        </div>
    </main>

    <!-- 页脚（统一管理员系统样式） -->
     <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
           <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <!-- JavaScript（加载动画逻辑） -->
    <script>
        // 页面加载动画：卡片延迟显示，提升视觉流畅度
        document.addEventListener('DOMContentLoaded', function() {
            const cards = document.querySelectorAll('.hover-lift');
            
            cards.forEach((card, index) => {
                setTimeout(() => {
                    card.classList.add('visible');
                }, 80 * index);
            });
        });
    </script>
</body>
</html>