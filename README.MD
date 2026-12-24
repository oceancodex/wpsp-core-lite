# WPSP Framework - WordPress Starter Plugin - Core - Lite

## Quy tắc khi sửa core

`wpsp-core-lite` không dùng Illuminate, nhưng plugin viết trên nó phải chuyển sang `wpsp-core` được bằng cách đổi tên class. Vì vậy:

- Class công khai phải trùng tên và cách dùng với class trong `wpsp-core`, hoặc với class tương ứng của Laravel. Trường hợp thứ hai: thêm một dòng vào bảng đổi tên trong `UPGRADE.md` của `wpsp-lite`.
- Kết quả khác Laravel thì sửa Lite theo Laravel. Nếu cố ý để khác, ghi vào mục "Những chỗ hoạt động khác Lite" của `UPGRADE.md`.
- `wpsp-core` không chứa code dành riêng cho Lite.
- Trước khi phát hành, chạy trong `wpsp-lite`: `php tests/Upgrade/check.php ../wpsp-lite-upgrade`.
