# HƯỚNG DẪN CÀI ĐẶT & CHẠY DỰ ÁN TECHSTORE (WEBSITE + AI DỰ BÁO)

Tài liệu này hướng dẫn chi tiết từng bước để cài đặt và khởi chạy toàn bộ hệ thống **TechStore** (bao gồm **Website Thương mại điện tử Laravel** và **Mô-đun AI Dự báo nhu cầu & Đề xuất nhập kho Python FastAPI**) trên máy tính mới.

---

## PHẦN 1. CÁC PHẦN MỀM CẦN CÀI TRÊN MÁY

Trước khi chạy dự án, hãy đảm bảo máy tính đã cài đặt 5 công cụ miễn phí sau:

1. **XAMPP (hoặc Laragon):** Có sẵn **PHP >= 8.3** và **MySQL >= 8.0**
   - Tải tại: https://www.apachefriends.org/ hoặc https://laragon.org/
2. **Composer (Trình quản lý thư viện PHP):**
   - Tải tại: https://getcomposer.org/download/
3. **Node.js (Bản LTS >= 18 hoặc 20):**
   - Tải tại: https://nodejs.org/
4. **Python (Khuyên dùng bản Python 3.10 đến 3.12):**
   - Tải tại: https://www.python.org/downloads/
   - ⚠️ **Lưu ý cực kỳ quan trọng khi cài Python trên Windows:** Nhớ tích chọn ô **`[x] Add python.exe to PATH`** ở màn hình cài đặt đầu tiên trước khi bấm *Install Now*.
5. **Git** (tùy chọn nếu tải code từ GitHub): https://git-scm.com/

### Kiểm tra nhanh máy đã nhận đủ công cụ chưa
Mở **Terminal / PowerShell / CMD** và gõ lần lượt:
```powershell
php -v
composer -V
node -v
python --version
```
*(Nếu cả 4 lệnh đều hiện ra số phiên bản là máy đã sẵn sàng!)*

---

## PHẦN 2. CÀI ĐẶT LẦN ĐẦU TIÊN (CHỈ CẦN LÀM 1 LẦN DUY NHẤT)

### Bước 1: Bật MySQL và Tạo Database rỗng tên `techstore`
1. Mở **XAMPP Control Panel** (hoặc Laragon) → Bấm nút **Start** ở dòng **MySQL** (và **Apache** nếu muốn mở phpMyAdmin).
2. Mở trình duyệt vào http://localhost/phpmyadmin.
3. Bấm **New (Mới)** ở cột bên trái → Nhập tên Database là:
   ```text
   techstore
   ```
   Chọn bảng mã `utf8mb4_unicode_ci` → Bấm **Create (Tạo)**.

---

### Bước 2: Cài đặt Website chính (Laravel)
Mở cửa sổ **PowerShell** hoặc **Terminal** ngay tại thư mục gốc của dự án (nơi chứa file `artisan` và `composer.json`), chạy lần lượt từng lệnh sau:

```powershell
# 1. Cài đặt thư viện PHP cho Laravel
composer install

# 2. Cài đặt thư viện giao diện & Biên dịch CSS/JS
npm install
npm run build

# 3. Tạo file cấu hình môi trường .env từ file mẫu
copy .env.example .env

# 4. Sinh khóa bảo mật cho ứng dụng
php artisan key:generate
```

Mở file **`.env`** vừa tạo bằng VS Code hoặc Notepad, kiểm tra đoạn cấu hình Database và AI đảm bảo đúng như sau (mặc định XAMPP `DB_USERNAME=root` và `DB_PASSWORD=` để trống):

```env
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=techstore
DB_USERNAME=root
DB_PASSWORD=

AI_SERVICE_URL=http://127.0.0.1:8001
AI_SERVICE_TOKEN=techstore-internal-ai-secret-token-2026
AI_SERVICE_TIMEOUT=30
AI_SERVICE_TRAINING_TIMEOUT=120
```

Sau khi lưu file `.env`, chạy lệnh tạo bảng và nạp toàn bộ dữ liệu mẫu (sản phẩm, danh mục, đơn hàng mẫu, và tập dữ liệu lịch sử 180 ngày cho AI):

```powershell
php artisan migrate --seed
```

---

### Bước 3: Cài đặt Dịch vụ AI Dự báo (`ai-service` – Python)
Vẫn trong Terminal (hoặc mở Terminal tại thư mục dự án), di chuyển vào thư mục `ai-service` và cài đặt môi trường ảo Python:

```powershell
# 1. Vào thư mục ai-service
cd ai-service

# 2. Tạo môi trường ảo Python (.venv)
python -m venv .venv

# 3. Tạo file cấu hình .env cho AI Service
copy .env.example .env

# 4. Cài đặt các thư viện AI (FastAPI, XGBoost, Pandas, Scikit-learn...)
# Dùng trực tiếp đường dẫn này trên Windows để không bao giờ bị lỗi quyền PowerShell:
.\.venv\Scripts\pip.exe install -r requirements.txt
```
*(Nếu dùng macOS/Linux thì thay dòng số 3 & 4 bằng: `cp .env.example .env` và `./.venv/bin/pip install -r requirements.txt`).*

> **Lưu ý:** Nếu MySQL trên máy bạn có đặt mật khẩu cho tài khoản `root`, nhớ điền mật khẩu đó vào dòng `DB_PASSWORD=` trong cả 2 file: `/.env` (thư mục gốc) và `/ai-service/.env`.

---

## PHẦN 3. CÁCH BẬT DỰ ÁN LÊN CHẠY HÀNG NGÀY (KHI ĐI BÁO CÁO / DEMO)

Mỗi lần mở máy lên để chạy dự án hoặc đi bảo vệ đồ án, bạn **KHÔNG cần cài lại** Phần 2 nữa mà chỉ cần làm đúng **3 thao tác** sau:

### 1. Bật MySQL
Mở **XAMPP** (hoặc Laragon) → Bấm **Start** cho **MySQL**.

### 2. Mở Cửa sổ Terminal số 1 – Chạy AI Service (Cổng 8001)
Tại thư mục gốc của dự án, chạy:
```powershell
cd ai-service
.\.venv\Scripts\uvicorn.exe app.main:app --reload --host 127.0.0.1 --port 8001
```
*(Giữ nguyên cửa sổ này đang chạy, khi thấy dòng `Uvicorn running on http://127.0.0.1:8001` là AI đã bật thành công!)*

### 3. Mở Cửa sổ Terminal số 2 – Chạy Website Laravel (Cổng 8000)
Mở thêm **1 cửa sổ Terminal mới** tại thư mục gốc của dự án, chạy:
```powershell
php artisan serve
```
*(Giữ nguyên cửa sổ này đang chạy, khi thấy dòng `Server running on [http://127.0.0.1:8000]` là Website đã sẵn sàng!)*

---

## PHẦN 4. ĐƯỜNG DẪN TRUY CẬP & TÀI KHOẢN ĐĂNG NHẬP

Sau khi bật cả 2 Terminal trên, mở trình duyệt Chrome / Edge truy cập:

### 1. Giao diện Mua hàng cho Khách hàng (Storefront)
- **Trang chủ:** http://127.0.0.1:8000
- **Tài khoản Khách hàng có sẵn để test mua hàng / xem đơn:**
  - **Email:** `customer@techstore.vn`
  - **Mật khẩu:** `password123`

### 2. Giao diện Quản trị viên & AI Dự báo (Admin Portal)
- **Link đăng nhập Admin:** http://127.0.0.1:8000/admin/login
- **Tài khoản Quản trị viên:**
  - **Email:** `admin@techstore.vn`
  - **Mật khẩu:** `password123`

### 3. Hướng dẫn xem Mô hình AI trên giao diện Admin
1. Sau khi đăng nhập Admin, nhìn thanh menu bên trái → Kéo xuống mục **AI DỰ BÁO** → Bấm vào **AI Dashboard** (http://127.0.0.1:8000/admin/ai).
2. Ngay lần đầu bật `uvicorn` (mục 3.2), Python AI Service đã **tự động huấn luyện sẵn mô hình XGBoost** từ 2.985 đơn hàng lịch sử trong MySQL (hoặc bạn có thể bấm nút **"Huấn Luyện Lại Mô Hình"** bất kỳ lúc nào, chỉ mất ~3 giây trên CPU).
3. Bạn có thể mở ngay toàn bộ các chức năng AI để trình bày:
   - **AI Dashboard (`/admin/ai`):** Tổng quan nhu cầu 7 ngày / 30 ngày, số mặt hàng nguy cơ đứt hàng & tồn dư thừa.
   - **Dự Báo Chi Tiết (`/admin/ai/forecast`):** Chọn từng sản phẩm để xem biểu đồ đường Thực tế 30 ngày qua nối tiếp Dự báo 7/30 ngày tới.
   - **Đề Xuất Nhập Kho (`/admin/ai/recommendations`):** Xem gợi ý số lượng cần nhập, cảnh báo `CRITICAL` / `WARNING` / `NORMAL` / `OVERSTOCK`, thử đổi số ngày chờ hàng (`Lead time`) để thấy hệ thống tự tính lại.
   - **Đánh Giá Mô Hình (`/admin/ai/evaluation`):** Bảng chứng minh độ chính xác khoa học (`MAE`, `RMSE`, `Safe MAPE`, `WAPE`) và so sánh mô hình XGBoost với trung bình 7 ngày (`MA-7`).

---

## PHẦN 5. XỬ LÝ NHANH CÁC LỖI THƯỜNG GẶP TRÊN MÁY MỚI

1. **Lỗi `SQLSTATE[HY000] [2002] No connection could be made...`**
   - *Nguyên nhân:* Chưa bật MySQL trong XAMPP hoặc sai tên database/mật khẩu trong `.env`.
   - *Cách sửa:* Bật MySQL trong XAMPP và kiểm tra đã tạo database tên `techstore` trong phpMyAdmin chưa.

2. **Trang Admin AI báo `Python AI Service (FastAPI) hiện đang ngoại tuyến`**
   - *Nguyên nhân:* Quên chưa bật **Cửa sổ Terminal số 1** (chạy `uvicorn` ở cổng `8001`), hoặc đã tắt nhầm cửa sổ đó.
   - *Cách sửa:* Chạy lại lệnh ở mục **3.2** rồi bấm F5 tải lại trang web. (Lưu ý: dù tắt AI Service thì trang bán hàng ngoài Storefront vẫn chạy bình thường — đây là tính năng chịu lỗi an toàn của hệ thống).

3. **Lỗi khi chạy `composer install` báo thiếu `ext-zip` hoặc `ext-gd`**
   - *Cách sửa:* Mở XAMPP Control Panel → Bấm nút **Config** ở dòng Apache → Chọn **PHP (`php.ini`)** → Nhấn `Ctrl + F` tìm `;extension=zip` → Xóa dấu chấm phẩy `;` ở đầu dòng thành `extension=zip` → Lưu lại file rồi đóng mở lại Terminal và chạy lại `composer install`.

4. **Lỗi `Unable to locate file in Vite manifest` (giao diện bị mất CSS)**
   - *Cách sửa:* Chạy lệnh `npm install` rồi `npm run build` tại thư mục gốc dự án.

5. **Cách chạy kiểm tra tự động toàn bộ dự án (nếu giảng viên yêu cầu xem Test):**
   ```powershell
   # Kiểm tra 117 bài test tự động phía Laravel:
   php vendor/bin/phpunit

   # Kiểm tra 13 bài test tự động phía Python AI:
   .\ai-service\.venv\Scripts\pytest.exe ai-service\tests -v
   ```
