// =====================================================================
// 明細の「保管場所 → 商品」の選び方（出庫・在庫調整の減らす・商品移動で使う）
//
// 使い方：画面の中に次を用意してから、このファイルを読み込む
//   ・id="lines"          … 明細の行を並べる場所（lines.js と同じ）
//   ・id="stock-choices"  … 保管場所ごとの商品の一覧（<script type="application/json">）
//   各行に、name="box_id[]" と name="product_id[]" の選択欄を置く
// =====================================================================

{
  const lines = document.getElementById("lines");
  const dataTag = document.getElementById("stock-choices");

  if (lines && dataTag) {
    const choices = JSON.parse(dataTag.textContent);

    // 明細全体で「選び直した」を受け止める（あとから追加した行でも動くように）
    lines.addEventListener("change", (event) => {
      const boxSelect = event.target;
      if (!boxSelect.matches('select[name="box_id[]"]')) {
        return;
      }

      const row = boxSelect.closest(".line-row");
      const productSelect = row.querySelector('select[name="product_id[]"]');
      const box = choices.find((b) => String(b.id) === boxSelect.value);

      // 商品の選択欄を空にして、選んだ保管場所の中身だけを入れ直す
      productSelect.replaceChildren(
        new Option(box ? "商品を選択" : "先に保管場所を選択", ""),
      );
      if (box) {
        for (const item of box.items) {
          productSelect.add(
            new Option(`${item.label}（残り ${item.qty}）`, String(item.id)),
          );
        }
      }
    });
  }
}
