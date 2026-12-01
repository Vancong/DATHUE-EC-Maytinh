<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $defaultPassword = Hash::make('password123');

        // Admin account
        User::updateOrCreate(
            ['email' => 'admin@techstore.vn'],
            [
                'name' => 'Quản Trị Viên TechStore',
                'phone' => '0901234567',
                'address' => 'Tòa nhà TechStore, Số 1 Đại Cồ Việt, Hai Bà Trưng, Hà Nội',
                'role' => 'admin',
                'is_active' => true,
                'password' => $defaultPassword,
                'email_verified_at' => now(),
            ]
        );

        // Demo customer default
        User::updateOrCreate(
            ['email' => 'customer@techstore.vn'],
            [
                'name' => 'Nguyễn Văn Khách',
                'phone' => '0987654321',
                'address' => 'Số 123 Đường Nguyễn Trãi, Phường Bến Thành, Quận 1, TP. Hồ Chí Minh',
                'role' => 'customer',
                'is_active' => true,
                'password' => $defaultPassword,
                'email_verified_at' => now(),
            ]
        );

        // Additional realistic customers
        $customers = [
            [
                'email' => 'hoang.nam@gmail.com',
                'name' => 'Trần Hoàng Nam',
                'phone' => '0912345678',
                'address' => 'Số 45 Phố Huế, Phường Hàng Bài, Quận Hoàn Kiếm, Hà Nội',
            ],
            [
                'email' => 'le.minh.quan@gmail.com',
                'name' => 'Lê Minh Quân',
                'phone' => '0934567890',
                'address' => 'Số 88 Đường Bạch Đằng, Phường Thạch Thang, Quận Hải Châu, Đà Nẵng',
            ],
            [
                'email' => 'pham.thanh.hang@gmail.com',
                'name' => 'Phạm Thanh Hằng',
                'phone' => '0978901234',
                'address' => 'Số 12 Đại lộ Hòa Bình, Phường Tân An, Quận Ninh Kiều, Cần Thơ',
            ],
            [
                'email' => 'vu.duc.thang@gmail.com',
                'name' => 'Vũ Đức Thắng',
                'phone' => '0966778899',
                'address' => 'Số 204 Lạch Tray, Quận Ngô Quyền, Hải Phòng',
            ],
            [
                'email' => 'nguyen.minh.tuan@gmail.com',
                'name' => 'Nguyễn Minh Tuấn',
                'phone' => '0903112233',
                'address' => 'Số 18 Nguyễn Chí Thanh, Quận Đống Đa, Hà Nội',
            ],
            [
                'email' => 'tran.bao.ngoc@gmail.com',
                'name' => 'Trần Bảo Ngọc',
                'phone' => '0914223344',
                'address' => 'Số 215 Điện Biên Phủ, Quận Bình Thạnh, TP. Hồ Chí Minh',
            ],
            [
                'email' => 'le.quoc.anh@gmail.com',
                'name' => 'Lê Quốc Anh',
                'phone' => '0988334455',
                'address' => 'Số 56 Nguyễn Văn Linh, Quận Hải Châu, Đà Nẵng',
            ],
            [
                'email' => 'pham.gia.huy@gmail.com',
                'name' => 'Phạm Gia Huy',
                'phone' => '0977445566',
                'address' => 'Số 92 Võ Văn Ngân, TP. Thủ Đức, TP. Hồ Chí Minh',
            ],
            [
                'email' => 'hoang.thu.trang@gmail.com',
                'name' => 'Hoàng Thu Trang',
                'phone' => '0938556677',
                'address' => 'Số 104 Cầu Giấy, Quận Cầu Giấy, Hà Nội',
            ],
            [
                'email' => 'do.thanh.dat@gmail.com',
                'name' => 'Đỗ Thành Đạt',
                'phone' => '0969667788',
                'address' => 'Số 33 Lê Lợi, TP. Huế',
            ],
            [
                'email' => 'bui.khanh.linh@gmail.com',
                'name' => 'Bùi Khánh Linh',
                'phone' => '0945778899',
                'address' => 'Số 77 Trần Phú, TP. Nha Trang, Khánh Hòa',
            ],
            [
                'email' => 'dang.hoang.long@gmail.com',
                'name' => 'Đặng Hoàng Long',
                'phone' => '0909889900',
                'address' => 'Số 140 Cộng Hòa, Quận Tân Bình, TP. Hồ Chí Minh',
            ],
        ];

        foreach ($customers as $c) {
            User::updateOrCreate(
                ['email' => $c['email']],
                [
                    'name' => $c['name'],
                    'phone' => $c['phone'],
                    'address' => $c['address'],
                    'role' => 'customer',
                    'is_active' => true,
                    'password' => $defaultPassword,
                    'email_verified_at' => now(),
                ]
            );
        }
    }
}
