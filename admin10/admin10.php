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
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>10级管理员工作理念</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        primary: '#165DFF',
                        secondary: '#4080FF',
                        accent: '#FF7D00',
                        neutral: '#6B7280',
                        light: '#F9FAFB',
                        dark: '#1F2937'
                    },
                    fontFamily: {
                        sans: ['Inter', 'system-ui', 'sans-serif'],
                    },
                }
            }
        }
    </script>
    <style type="text/tailwindcss">
        @layer utilities {
            .text-shadow {
                text-shadow: 0 2px 4px rgba(0,0,0,0.1);
            }
            .card-hover {
                transition: all 0.3s ease;
            }
            .card-hover:hover {
                transform: translateY(-5px);
            }
            .section-divider {
                height: 3px;
                width: 50px;
                margin: 1rem 0;
            }
        }
    </style>
</head>
<body class="bg-gray-50 font-sans text-dark">
    <!-- 顶部导航 -->
    <header class="bg-white shadow-md sticky top-0 z-50 transition-all duration-300">
        <div class="container mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex justify-between items-center py-4">
                <div class="flex items-center space-x-2">
                    <a href="admin10_dashboard.php" class="text-primary hover:text-primary/80 text-sm flex items-center">
                        <i class="fa fa-angle-left mr-1"></i>返回控制台
                    </a>
					<i class="fa fa-university text-primary text-2xl"></i>
                    <h1 class="text-xl font-bold text-primary">管理员工作指南</h1>
                </div>
                
                <div class="flex items-center space-x-4">
                    <span class="hidden md:inline-flex items-center text-neutral">
                        <i class="fa fa-user-circle mr-1"></i>
                        <?php echo htmlspecialchars($admin_info['adminName'] ?? '管理员'); ?>
                    </span>
                    <span class="bg-primary/10 text-primary text-xs px-2 py-1 rounded-full">
                        10级管理员
                    </span>
                    <a href="../logout.php" class="text-neutral hover:text-primary transition-colors">
                        <i class="fa fa-sign-out"></i>
                    </a>
                </div>
            </div>
        </div>
    </header>

    <!-- 主内容区 -->
    <main class="container mx-auto px-4 sm:px-6 lg:px-8 py-8 md:py-12">
        <!-- 页面标题 -->
        <div class="text-center mb-12 md:mb-16">
            <h2 class="text-[clamp(1.8rem,4vw,2.8rem)] font-bold text-dark mb-4 text-shadow">
                管理工作核心理念
            </h2>
            <div class="section-divider bg-primary mx-auto"></div>
            <p class="text-neutral max-w-3xl mx-auto mt-4">
                以下原则如果之前你都没有做到，那么之前一定会是一段失败的经历。<br>从今天开始用心做到，不断积累人生的阅历，方有可能成就自己。
            </p>
        </div>

        <!-- 理念卡片容器 -->
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
            <!-- 理念一 -->
            <div class="bg-white rounded-xl shadow-md overflow-hidden card-hover">
                <div class="bg-primary/10 p-6">
                    <div class="w-12 h-12 bg-primary rounded-full flex items-center justify-center mb-4">
                        <i class="fa fa-lightbulb-o text-white text-xl"></i>
                    </div>
                    <h3 class="text-xl font-bold mb-2">用心做事</h3>
                    <p class="text-neutral text-sm">世上无难事，只怕有心人</p>
                </div>
                <div class="p-6">
                    <p class="text-gray-700 leading-relaxed">
                        任何事情如果你真的愿意用心去做，去思考一定能做的很好。反过来如果你做的不好，只能说明你还没有真的在用心做。<br><br>学霸和非学霸的区别其中很重要的一点就是用心。换句话说如果对学习用心了，就打开了成为学霸通道；对学习不用心，就关闭了成为学霸的通道。<br><br>学生的学习跟我们从事一份职业基本可以看成是同一类型的。敦城书院logo最下面的一行小字“学习唯更用心尔！”
                    </p>
                </div>
            </div>

            <!-- 理念二 -->
            <div class="bg-white rounded-xl shadow-md overflow-hidden card-hover">
                <div class="bg-secondary/10 p-6">
                    <div class="w-12 h-12 bg-secondary rounded-full flex items-center justify-center mb-4">
                        <i class="fa fa-bolt text-white text-xl"></i>
                    </div>
                    <h3 class="text-xl font-bold mb-2">保持勤快</h3>
                    <p class="text-neutral text-sm">勤能补拙，勤能成事</p>
                </div>
                <div class="p-6">
                    <p class="text-gray-700 leading-relaxed">
                        做事情一定要勤快，总想着怎么偷懒的人，结果会一生忙碌。仔细看看这个世界，你会发现是一群懒惰的人在给勤快的人打工。<br><br>是的，如果你原来的思想是一群勤快的工人在给懒惰的老板打工，那么你以前的认知大概率错了。就是放在古代，地主家往往是那个村子里最勤快的一家。<br><br>懒惰的人即使放在高位上，除了被人赶下来以外就是把这件事搞得谁都好不了。同样只要人勤快了，没有什么事情是很难的。最差的情况也会比一般人做的好！也就是说其实大多数人都是懒惰的，只要你勤快了，就胜过大多数人。
                    </p>
                </div>
            </div>

            <!-- 理念三 -->
            <div class="bg-white rounded-xl shadow-md overflow-hidden card-hover">
                <div class="bg-accent/10 p-6">
                    <div class="w-12 h-12 bg-accent rounded-full flex items-center justify-center mb-4">
                        <i class="fa fa-handshake-o text-white text-xl"></i>
                    </div>
                    <h3 class="text-xl font-bold mb-2">乐于付出</h3>
                    <p class="text-neutral text-sm">付出才有话语权</p>
                </div>
                <div class="p-6">
                    <p class="text-gray-700 leading-relaxed">
                       一个村子里是最有钱的有话语权，还是最有权的有话语权。我想跟你说都不是，谁为村子里付出最多，谁最有话语权。一个人高官从来不帮自己村里办事，回到村里吆五喝六的。也许没有人反对，但是真正按他说的去做的基本没有，甚至背地里还会反着干。<br><br>一个家族聚会，最有话语权的往往就是对家族付出最多的人。一个人想自己说的话别人都愿意听你的，最好的方式是你对他的付出，尤其是那种不求回报的付出。<br><br>不愿意付出，又想要别人的好处，还想别人都听你的，哪怕你是负责人，放心，背地里都是骂你的人。走掉的都是看不起你的员工。留下来的一般也是不做事跟你貌合神离的员工。
                    </p>
                </div>
            </div>

            <!-- 理念四 -->
            <div class="bg-white rounded-xl shadow-md overflow-hidden card-hover">
                <div class="bg-green-50 p-6">
                    <div class="w-12 h-12 bg-green-500 rounded-full flex items-center justify-center mb-4">
                        <i class="fa fa-graduation-cap text-white text-xl"></i>
                    </div>
                    <h3 class="text-xl font-bold mb-2">拒绝天赋论</h3>
                    <p class="text-neutral text-sm">唯手熟尔，水滴石穿</p>
                </div>
                <div class="p-6">
                    <p class="text-gray-700 leading-relaxed">
                        不要相信天赋，没有人天生就比你优秀。只要你愿意学习，日积月累、水滴石穿。牢记卖油翁的话“无他，唯手熟尔！”。<br><br>凡事通过正确的训练方式，剩下的就是时间的累计。尤其被人容易忽视的是思考的时间。如果你把心思都放在这件事上，你会不停的思索，这个时间的累计是很大一块。<br><br>量变会自然而然引发质变。所以一个人如果迷恋游戏、网络小说等特别消耗时间的事情，即使看着他上班很“努力”，但是他的时间累计总是不够的。往往不可能引起质变。然后他就会抱怨社会的不公或者说自己天赋不如人。
                    </p>
                </div>
            </div>

            <!-- 理念五 -->
            <div class="bg-white rounded-xl shadow-md overflow-hidden card-hover">
                <div class="bg-purple-50 p-6">
                    <div class="w-12 h-12 bg-purple-500 rounded-full flex items-center justify-center mb-4">
                        <i class="fa fa-heart text-white text-xl"></i>
                    </div>
                    <h3 class="text-xl font-bold mb-2">热爱教育</h3>
                    <p class="text-neutral text-sm">爱孩子，爱教育</p>
                </div>
                <div class="p-6">
                    <p class="text-gray-700 leading-relaxed">
                        一定要喜欢教育，如果你不喜欢教育或者我们通俗点讲不喜欢孩子。那你还在培训班工作的话，不仅仅带不好孩子，自己也会变得异常的暴躁。<br><br>因为家长带自己的孩子都那么难。他们一般会把自己实在带不了的孩子才送去培训班。所以培训班的孩子会更难带。<br><br>如果你不喜欢教育，一定会不利于这些孩子的成长，会毁掉他们下半辈子的。而你自己天天都活的很累、很辛苦！记住要从事教育事业一定要自己真的喜欢教育。否则你从事这个行业只会害人害己。
                    </p>
                </div>
            </div>

            <!-- 理念六 -->
            <div class="bg-white rounded-xl shadow-md overflow-hidden card-hover">
                <div class="bg-teal-50 p-6">
                    <div class="w-12 h-12 bg-teal-500 rounded-full flex items-center justify-center mb-4">
                        <i class="fa fa-bed text-white text-xl"></i>
                    </div>
                    <h3 class="text-xl font-bold mb-2">规律作息</h3>
                    <p class="text-neutral text-sm">早睡早起，精力充沛</p>
                </div>
                <div class="p-6">
                    <p class="text-gray-700 leading-relaxed">
                        调好自己的作息。为什么我把第四条“努力”加上引号？因为晚上不好好睡觉的努力都是假努力，就是那种甚至无法进行量的累计的努力，俗称无用功。<br><br>家长问我孩子怎样做能提升成绩？我回答的最多就是早点睡觉。早睡早起是有效学习/工作的基石。没有这个基石你所建筑的大楼很快就会倒塌甚至消失，又要从头来过。<br><br>一辈子庸庸碌碌，一事无成的重点就是没有积累。而要想每做一件事都能累积起来，通过不断地努力最终达成质变，那就先调好自己的作息。
                    </p>
                </div>
            </div>
        </div>

        <!-- 卖油翁经典段落 -->
        <div class="mt-16 bg-white rounded-xl shadow-md p-6 md:p-8 border-l-4 border-primary">
            <h3 class="text-xl font-bold mb-4 flex items-center">
                <i class="fa fa-book text-primary mr-2"></i>《卖油翁》经典段落
            </h3>
            <div class="pl-4 border-l-2 border-gray-200 italic text-gray-700 leading-relaxed">
                <p class="mb-2">陈康肃公尧咨善射，当世无双，公亦以此自矜。尝射于家圃，有卖油翁释担而立，睨之久而不去。见其发矢十中八九，但微颔之。</p>
                <p class="mb-2">康肃问曰："汝亦知射乎？吾射不亦精乎？"翁曰："无他，但手熟尔。"</p>
                <p class="mb-2">康肃忿然曰："尔安敢轻吾射！"翁曰："以我酌油知之。"乃取一葫芦置于地，以钱覆其口，徐以杓酌油沥之，自钱孔入，而钱不湿。</p>
                <p>因曰："我亦无他，唯手熟尔。"康肃笑而遣之。</p>
            </div>
        </div>

        <!-- 行动指引 -->
        <div class="mt-12 text-center">
            <a href="admin10_dashboard.php" class="inline-flex items-center px-6 py-3 bg-primary text-white rounded-lg font-medium hover:bg-primary/90 transition-colors shadow-md">
                <i class="fa fa-arrow-left mr-2"></i> 返回管理控制台
            </a>
        </div>
    </main>
    <br><br>
     <!-- 页脚 -->
    <footer class="bg-white border-t border-gray-200 py-4 fixed bottom-0 left-0 right-0">
        <div class="container mx-auto px-4 text-center text-gray-500 text-sm">
           <?php include '../public/copyright.php'; ?>
        </div>
    </footer>

    <script>
        // 滚动时改变导航栏样式
        window.addEventListener('scroll', function() {
            const header = document.querySelector('header');
            if (window.scrollY > 10) {
                header.classList.add('py-2');
                header.classList.remove('py-4');
            } else {
                header.classList.add('py-4');
                header.classList.remove('py-2');
            }
        });

        // 平滑滚动
        document.querySelectorAll('a[href^="#"]').forEach(anchor => {
            anchor.addEventListener('click', function (e) {
                e.preventDefault();
                document.querySelector(this.getAttribute('href')).scrollIntoView({
                    behavior: 'smooth'
                });
            });
        });
    </script>
</body>
</html>
    