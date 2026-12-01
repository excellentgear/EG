/** 庫存管理（views/pages/stock.php）越南文字典：中文 => Tiếng Việt。沒列的字串維持中文。
 *  目前涵蓋：分頁列、「領庫印標籤」分頁與其跳窗。列印出來的標籤本身屬正式表單，維持中文。 */
if (window.EGI18N) EGI18N.add({
    // 分頁列
    '📦 庫存列表': '📦 Danh sách tồn kho',
    '📊 分析報表': '📊 Báo cáo phân tích',
    '📋 庫存盤點': '📋 Kiểm kê kho',
    '⚙️ 主資料設定': '⚙️ Cài đặt dữ liệu gốc',
    '📋 領庫需求': '📋 Yêu cầu xuất kho',
    '📥 入庫單': '📥 Phiếu nhập kho',
    '📊 異動紀錄': '📊 Lịch sử biến động',
    '🏷️ 領庫印標籤': '🏷️ In tem xuất kho',
    // 領庫印標籤分頁
    '領庫印標籤': 'In tem xuất kho',
    '（近 30 天出庫紀錄）': '(Phiếu xuất kho 30 ngày qua)',
    '客戶ID或名稱（可模糊）': 'Mã hoặc tên khách hàng (tìm gần đúng)',
    '料號（可模糊）': 'Mã hàng (tìm gần đúng)',
    '列印設定': 'Cài đặt in',
    '列印標籤': 'In tem',
    '出庫日期': 'Ngày xuất kho',
    '客戶': 'Khách hàng',
    '料號': 'Mã hàng',
    '出庫數量': 'Số lượng xuất',
    '列印紀錄': 'Lịch sử in',
    '載入中...': 'Đang tải...',
    // 列印跳窗
    '列印領庫標籤': 'In tem xuất kho',
    '總數量可修改；每箱數量留空＝整筆印 1 張。已印過的仍可重印，每次列印都會寫入列印紀錄。':
        'Có thể sửa tổng số lượng; để trống số lượng mỗi thùng = in 1 tem cho cả lô. Tem đã in vẫn có thể in lại, mỗi lần in đều được ghi vào lịch sử in.',
    '總數量': 'Tổng số lượng',
    '每箱數量': 'Số lượng mỗi thùng',
    '張數': 'Số tem',
    '取消': 'Hủy',
    '列印': 'In'
});
