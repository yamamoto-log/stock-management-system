// 画面全体の共通の動き（footer.php から読み込む）
// スマートフォンで、左のメニューを開いたり閉じたりする
(function () {
  const toggle = document.querySelector("[data-nav-toggle]");
  if (!toggle) {
    return; // ログイン画面など、メニューがない画面
  }

  function setOpen(open) {
    document.body.classList.toggle("nav-open", open);
    toggle.setAttribute("aria-expanded", open ? "true" : "false");
    toggle.setAttribute(
      "aria-label",
      open ? "メニューを閉じる" : "メニューを開く",
    );
  }

  // メニューのボタンを押したら、開く・閉じるを切り替える
  toggle.addEventListener("click", function () {
    setOpen(!document.body.classList.contains("nav-open"));
  });

  // 後ろの暗い幕を押したら閉じる
  document.querySelectorAll("[data-nav-close]").forEach(function (el) {
    el.addEventListener("click", function () {
      setOpen(false);
    });
  });

  // Esc キーで閉じる
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape") {
      setOpen(false);
    }
  });
})();
