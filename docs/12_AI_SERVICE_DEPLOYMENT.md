# 12. HƯỚNG DẪN CÀI ĐẶT, TRIỂN KHAI & KỊCH BẢN DEMO HỘI ĐỒNG (AI SERVICE DEPLOYMENT & DEMO GUIDE)

Tài liệu này hướng dẫn từng bước cách khởi chạy độc lập hệ thống Laravel 13 cùng Python AI Microservice trên máy cá nhân (CPU) hoặc qua Docker Compose, đồng thời cung cấp kịch bản trình bày trực tiếp trước Hội đồng chấm Đồ án 2.

---

## 1. Yêu Cầu Môi Trường (Không Cần GPU)

- **PHP:** `>= 8.3` & Composer `>= 2.x`
- **Cơ sở dữ liệu:** MySQL `>= 8.0` (ví dụ XAMPP / Laragon / MySQL Community)
- **Node.js:** `>= 18.x` & npm
- **Python:** `>= 3.10` (chạy hoàn toàn bằng CPU tiêu chuẩn)

---

## 2. Cấu Hình Biến Môi Trường (`.env`)

### 2.1. Tại thư mục gốc Laravel (`/.env`)
Đảm bảo các biến kết nối nội bộ tới AI Service được khai báo (không hardcode trong code):
```env
AI_SERVICE_URL=http://127.0.0.1:8001
AI_SERVICE_TOKEN=techstore-internal-ai-secret-token-2026
AI_SERVICE_TIMEOUT=30
AI_SERVICE_TRAINING_TIMEOUT=120
AI_DEFAULT_LEAD_TIME_DAYS=5
AI_DEFAULT_SAFETY_STOCK_DAYS=2
```

### 2.2. Tại thư mục Python Service (`/ai-service/.env`)
Sao chép từ file mẫu `ai-service/.env.example`:
```bash
cd ai-service
cp .env.example .env
```
Kiểm tra `AI_SERVICE_TOKEN` trùng khớp với file `.env` của Laravel và cấu hình MySQL trỏ tới cùng database `techstore`:
```env
AI_HOST=127.0.0.1
AI_PORT=8001
AI_SERVICE_TOKEN=techstore-internal-ai-secret-token-2026
AI_ALLOWED_ORIGINS=http://127.0.0.1:8000,http://localhost:8000

DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=techstore
DB_USERNAME=root
DB_PASSWORD=
```

---

## 3. Khởi Chạy Độc Lập Hai Dịch Vụ Trên Local

### Bước 1: Khởi tạo Database, Nạp dữ liệu & Chạy Laravel (Terminal 1)
```bash
# Tại thư mục gốc dự án
composer install
npm install && npm run build

# Chạy migration tạo các bảng AI (KHÔNG dùng migrate:fresh nếu đang có dữ liệu thật)
php artisan migrate

# Nạp dữ liệu đơn hàng lịch sử 180 ngày (nếu chưa chạy --seed)
php artisan db:seed --class=HistoricalOrderSeeder

# Khởi động Laravel Web Server tại cổng 8000
php artisan serve
```

### Bước 2: Khởi tạo Virtual Environment & Chạy Python FastAPI (Terminal 2)
```bash
cd ai-service

# Tạo môi trường ảo Python
python -m venv .venv

# Kích hoạt môi trường ảo:
# - Trên Windows PowerShell:
.\.venv\Scripts\Activate.ps1
# - Trên Windows CMD:
.\.venv\Scripts\activate.bat
# - Trên macOS / Linux:
source .venv/bin/activate

# Cài đặt thư viện (FastAPI, XGBoost, Pandas, Scikit-learn, SQLAlchemy,...)
pip install -r requirements.txt

# Khởi chạy AI Microservice tại cổng 8001
uvicorn app.main:app --reload --host 127.0.0.1 --port 8001
```
- Kiểm tra nhanh trạng thái AI Service: mở `http://127.0.0.1:8001/health` hoặc tài liệu OpenAPI tự động tại `http://127.0.0.1:8001/docs`.

---

## 4. Tùy Chọn Chạy AI Service Bằng Docker Compose

Dự án tích hợp sẵn `ai-service/Dockerfile` và `docker-compose.ai.yml` nếu muốn đóng gói môi trường Python độc lập mà không bắt buộc chuyển đổi toàn bộ Laravel sang Docker:

```bash
docker compose -f docker-compose.ai.yml up --build -d
```
Container `techstore-ai-service` sẽ lắng nghe ở cổng `8001`, kết nối tới MySQL máy chủ qua `host.docker.internal` và lưu bền vững model đã huấn luyện tại thư mục `./ai-service/app/models`.

---

## 5. Chạy Kiểm Thử Tự Động Toàn Hệ Thống

```bash
# 1. Kiểm tra chuẩn PSR-12 (Laravel Pint) + Toàn bộ PHPUnit Tests (trên SQLite :memory:)
composer test:all

# 2. Chạy bộ kiểm thử Python AI Service (trên SQLite cô lập)
cd ai-service
.\.venv\Scripts\pytest -v
```

---

## 6. Kịch Bản Demo Trực Tiếp Cho Giảng Viên Hội Đồng

1. **Đăng nhập Admin Portal:**
   - Truy cập `http://127.0.0.1:8000/admin/login` (`admin@techstore.vn` / `password123`).
   - Trên thanh menu trái, chỉ vào mục **AI DỰ BÁO** gồm 3 phân trang chính.
2. **Trình diễn Huấn luyện thực tế mô hình XGBoost (`Dự Báo Nhu Cầu AI`):**
   - Mở `AI Dashboard` (`/admin/ai`). Giải thích rõ hệ thống kiểm tra số đơn `delivered` thực tế (13 đơn) và minh bạch gắn nhãn đang dùng **Demo Forecast Dataset (Mô phỏng có kiểm soát – 180 ngày)**.
   - Bấm nút **Huấn Luyện Ngay**: Python FastAPI đọc dữ liệu, tạo 22 biến trễ/lịch/giá, chia Chronological Train/Val/Test và huấn luyện `xgboost_poisson` thực tế trong ~3 giây, sinh mã phiên bản mới (ví dụ `xgb-v20261201-...`).
   - Chuyển đổi qua lại nút **7 Ngày** và **30 Ngày**, bấm **Lưu Dự Báo** để ghi nhận kết quả vào bảng `ai_forecast_runs` & `ai_forecast_results`.
3. **Phân tích Chi tiết Dự báo từng sản phẩm (`Chi Tiết Dự Báo`):**
   - Bấm vào sản phẩm bán chạy (ví dụ `Logitech G Pro X Superlight 2` hoặc `Tai nghe SteelSeries Arctis Nova Pro`) và sản phẩm cao cấp bán chậm (`MacBook Pro 16 M3 Max`).
   - Trình bày biểu đồ **Actual vs Predicted** (30 ngày lịch sử thực tế nối tiếp đường dự báo đệ quy 7/30 ngày kèm biên trên 80%), nhận xét nhịp tăng vào Thứ Bảy – Chủ Nhật.
4. **Hỗ trợ Ra quyết định Nhập kho (`Đề Xuất Nhập Kho AI`):**
   - Mở `/admin/ai/recommendations`. Chỉ rõ 4 nhóm cảnh báo thực tế: `CRITICAL` (nguy cơ đứt hàng trong thời gian chờ Lead Time), `WARNING`, `NORMAL`, và `OVERSTOCK` (tồn kho dư thừa > 75 ngày tiêu thụ).
   - Thay đổi thử thông số giả định `Lead Time` từ `5` ngày lên `10` ngày và bấm **Cập Nhật Thông Số** để giảng viên thấy số lượng đề xuất nhập và điểm `ROP` tự động tính toán lại ngay lập tức.
   - Bấm **+ Nhập Kho Thủ Công** trên dòng sản phẩm `CRITICAL` để chứng minh AI chỉ đưa ra khuyến nghị an toàn, quyền quyết định chọn Nhà cung cấp và xác nhận nhập kho vẫn thuộc về Quản trị viên.
5. **Chứng minh Độ chính xác Khoa học (`Đánh Giá Mô Hình AI`):**
   - Mở `/admin/ai/evaluation`. Giải thích cách chia 70% Train – 15% Validation – 15% Test theo thời gian, cách tính **Safe Non-Zero MAPE** không chia cho 0, và bảng đối chiếu chứng minh XGBoost đạt `MAE = 1.3522` tốt hơn cả `Baseline MA-7 (1.4254)` lẫn `Baseline Lag-7 (1.6653)`.
6. **Chứng minh Khả năng Chịu lỗi (Fault Tolerance):**
   - Tắt thử cửa sổ `uvicorn` ở Terminal 2 rồi tải lại trang `AI Dashboard` và trang chủ `Storefront`: Admin hiện thông báo `Offline` thân thiện không văng lỗi 500, còn khách hàng ngoài trang chủ vẫn mua hàng COD bình thường.
