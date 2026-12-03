<?php
declare(strict_types=1);

namespace Bank;

final class Universe
{
    /** @return list<array{ts_code:string,name:string,board_type:string,is_index?:int}> */
    public static function catalog(): array
    {
        $rows = [
            ['601398.SH', '工商银行', '国有大行'],
            ['601939.SH', '建设银行', '国有大行'],
            ['601288.SH', '农业银行', '国有大行'],
            ['601988.SH', '中国银行', '国有大行'],
            ['601328.SH', '交通银行', '国有大行'],
            ['601658.SH', '邮储银行', '国有大行'],
            ['600036.SH', '招商银行', '股份行'],
            ['600000.SH', '浦发银行', '股份行'],
            ['600016.SH', '民生银行', '股份行'],
            ['600015.SH', '华夏银行', '股份行'],
            ['601166.SH', '兴业银行', '股份行'],
            ['601998.SH', '中信银行', '股份行'],
            ['601818.SH', '光大银行', '股份行'],
            ['601916.SH', '浙商银行', '股份行'],
            ['000001.SZ', '平安银行', '股份行'],
            ['601229.SH', '上海银行', '城商行'],
            ['600919.SH', '江苏银行', '城商行'],
            ['601009.SH', '南京银行', '城商行'],
            ['601169.SH', '北京银行', '城商行'],
            ['002142.SZ', '宁波银行', '城商行'],
            ['600926.SH', '杭州银行', '城商行'],
            ['002936.SZ', '郑州银行', '城商行'],
            ['002948.SZ', '青岛银行', '城商行'],
            ['002966.SZ', '苏州银行', '城商行'],
            ['600928.SH', '西安银行', '城商行'],
            ['601187.SH', '厦门银行', '城商行'],
            ['601577.SH', '长沙银行', '城商行'],
            ['601665.SH', '齐鲁银行', '城商行'],
            ['601838.SH', '成都银行', '城商行'],
            ['601963.SH', '重庆银行', '城商行'],
            ['601997.SH', '贵阳银行', '城商行'],
            ['001227.SZ', '兰州银行', '城商行'],
            ['601128.SH', '常熟银行', '农商行'],
            ['002807.SZ', '江阴银行', '农商行'],
            ['002839.SZ', '张家港行', '农商行'],
            ['002958.SZ', '青农商行', '农商行'],
            ['600908.SH', '无锡银行', '农商行'],
            ['601077.SH', '渝农商行', '农商行'],
            ['601528.SH', '瑞丰银行', '农商行'],
            ['601825.SH', '沪农商行', '农商行'],
            ['601860.SH', '紫金银行', '农商行'],
            ['603323.SH', '苏农银行', '农商行'],
        ];
        $out = [];
        foreach ($rows as $i => $row) {
            $out[] = [
                'ts_code' => $row[0],
                'name' => $row[1],
                'board_type' => $row[2],
                'is_index' => 0,
                'sort_order' => $i + 1,
            ];
        }
        $out[] = [
            'ts_code' => 'BK0475',
            'name' => '东财银行板块',
            'board_type' => '指数',
            'is_index' => 1,
            'sort_order' => 0,
        ];
        return $out;
    }

    public static function symbol(string $tsCode): string
    {
        return explode('.', $tsCode)[0];
    }

    public static function exchange(string $tsCode): string
    {
        if ($tsCode === 'BK0475') {
            return 'BK';
        }
        return str_ends_with($tsCode, '.SZ') ? 'SZ' : 'SH';
    }

    public static function secid(string $tsCode): string
    {
        if ($tsCode === 'BK0475') {
            return '90.BK0475';
        }
        $symbol = self::symbol($tsCode);
        return (str_ends_with($tsCode, '.SZ') ? '0.' : '1.') . $symbol;
    }
}
