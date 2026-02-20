<?php
/* 该程序是专门将图片展示出来用*/

// 接收图片路径参数并验证（增强安全性）
$imageUrl = isset($_GET['url']) ? $_GET['url'] : '';
// 过滤路径中的危险字符（防止目录遍历攻击）
$imageUrl = preg_replace('/\.\.\//', '', $imageUrl);
if (empty($imageUrl) || !file_exists('../' . $imageUrl)) {
    echo '<div style="color: white; text-align: center; padding: 20px;">图片路径无效或图片不存在</div>';
    exit;
echo $imageUrl;
}
?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>图片查看</title>
    <link href="https://cdn.jsdelivr.net/npm/font-awesome@4.7.0/css/font-awesome.min.css" rel="stylesheet">
    <style>
        html, body {
            margin: 0;
            padding: 0;
            width: 100%;
            height: 100%;
            background-color: #000; /* 黑色背景突出图片 */
            overflow: hidden; /* 隐藏页面滚动条 */
        }
        .image-container {
            width: 100%;
            height: 100%;
            display: flex;
            justify-content: center; /* 水平居中 */
            align-items: center;     /* 垂直居中 */
            position: relative;
        }
        #viewer-image {
            max-width: 90vw;   /* 最大宽度不超过窗口90% */
            max-height: 90vh;  /* 最大高度不超过窗口90% */
            object-fit: contain; /* 保持图片比例，不拉伸 */
            box-shadow: 0 0 20px rgba(0,0,0,0.3); /* 增加轻微阴影突出图片 */
        }
        .close-btn {
            position: absolute;
            top: 20px;
            right: 20px;
            background-color: rgba(0,0,0,0.5);
            color: white;
            border: none;
            border-radius: 50%;
            width: 40px;
            height: 40px;
            font-size: 20px;
            cursor: pointer;
            display: flex;
            justify-content: center;
            align-items: center;
            z-index: 10;
            transition: all 0.3s;
        }
        .close-btn:hover {
            background-color: #ff4d4f; /* hover时变红，增强交互提示 */
            transform: scale(1.1);
        }
        /* 加载提示样式 */
        .loading {
            color: white;
            font-size: 18px;
            position: absolute;
            top: 50%;
            left: 50%;
            transform: translate(-50%, -50%);
        }
    </style>
</head>
<body>
    <div class="image-container">
        <!-- 关闭按钮 -->
        <button class="close-btn" onclick="window.close()" title="关闭窗口">
            <i class="fa fa-times"></i>
        </button>
        
        <!-- 加载提示（图片加载完成前显示） -->
        <div class="loading" id="loading">
            <i class="fa fa-circle-o-notch fa-spin mr-2"></i> 加载中...
        </div>
        
        <!-- 图片元素 -->
        <img id="viewer-image" 
             src="../<?php echo htmlspecialchars($imageUrl); ?>" 
             alt="图片查看"
             onload="document.getElementById('loading').style.display='none'">
    </div>

    <script>
        // 确保窗口在屏幕中居中（如果窗口被手动调整过，重新居中）
        function centerWindow() {
            // 获取屏幕和窗口的尺寸
            const screenWidth = window.screen.availWidth;
            const screenHeight = window.screen.availHeight;
            const windowWidth = window.outerWidth;
            const windowHeight = window.outerHeight;
            
            // 计算居中位置
            const left = Math.floor((screenWidth - windowWidth) / 2);
            const top = Math.floor((screenHeight - windowHeight) / 2);
            
            // 调整窗口位置
            window.moveTo(left, top);
        }
        
        // 页面加载完成后执行居中
        window.onload = centerWindow;
    </script>

	
</body>
</html>