<!-- 网页底部版权模块 - 增强版 -->
<footer class="copyright-footer-pro">
  <div class="copyright-wrap">
    <!-- 左侧：版权主体信息 -->
    <div class="copyright-left">
      <p class="copyright-main">
        © <span id="dynamic-year"></span> 敦成书院 
        <span class="copyright-sep">|</span> 敦成科技版权所有
    </p>
    </div>

  <!-- 右侧：常用链接（隐私政策、用户协议等） --></div>
</footer>

<style>
/* 增强版版权模块：左右布局，适配多内容 */
.copyright-footer-pro {
  width: 100%;
  padding: 0px 0;
  margin-top: auto; /* 若使用flex布局，可固定在页面底部 */
  background-color: #fff;
  border-top: 1px solid #eee; /* 顶部边框，区分内容区 */
  color: #888;
  font-size: 14px;
}

.copyright-wrap {
  max-width: 1200px;
  margin: 0 auto;
  padding: 0 20px; /* 移动端左右留白 */
  justify-content: space-between; /* 左右两端对齐 */
  align-items: center; /* 垂直居中 */
  flex-wrap: wrap; /* 移动端自动换行 */
}

/* 左侧版权信息 */
.copyright-left p {
  margin: 5px 0;
}
.copyright-sep {
  margin: 0 8px;
  color: #ddd; /* 分隔符浅灰色，弱化视觉 */
}
/* 右侧链接区 */
.copyright-links {
  display: flex;
  gap: 20px; /* 链接之间间距 */
  margin-top: 10px; /* 移动端换行后，与左侧保持距离 */
}
.copyright-links a {
  color: #888;
  text-decoration: none;
}
.copyright-links a:hover {
  color: #0066cc; /*  hover变色，提升交互 */
}
/* 响应式：移动端改为上下布局 */
@media (max-width: 768px) {
  .copyright-wrap {
    flex-direction: column;
    text-align: center; /* 移动端文字居中 */
  }
  .copyright-links {
    gap: 15px;
  }
}
</style>

<!-- 动态年份：自动获取当前年份，无需手动修改 -->
<script>
// 获取当前年份并插入到页面
document.getElementById('dynamic-year').innerText = new Date().getFullYear();
</script>