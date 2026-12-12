<?php

return [
    'welcome'                   => 'PlutoPHP\'ye hoş geldin, :name!',

    // Hata Sayfaları
    'error_occurred'            => 'Bir hata oluştu.',
    'errors.500_title'          => '500 - Bir şeyler ters gitti',
    'errors.500_message'        => 'Üzgünüz, sunucu dahili bir hatayla karşılaştı.',
    'errors.view_not_found'     => 'View :view bulunamadı',
    'errors.unsupported_db_driver' => 'Desteklenmeyen veritabanı sürücüsü: :driver',
    'errors.404_title'          => '404 - Bulunamadı',
    'errors.404_subtitle' => 'Sayfa bulunamadı',
    'errors.404_description' => 'Aranan sayfa bulunamadı.',
    'errors.401_title'          => '401 - Kimlik Doğrulanamadı',
    'errors.401_subtitle' => 'Kimlik Doğrulanamadı',
    'errors.401_description' => 'Bu sayfayı görüntülemek için yetkiniz yok.',


    // Hata Ayıklama Sayfası
    'debug.error'               => 'Hata',
    'debug.log_id'              => 'Log ID',
    'debug.log_file'            => 'Log Dosyası',
    'debug.suggestion'          => 'Öneri',
    'debug.previous_exception'  => 'Önceki İstisna',
    'debug.arguments'           => 'Argümanlar',
    'debug.no_data'             => 'Veri yok.',
    'debug.tab_exception'       => 'İstisna',
    'debug.tab_request'         => 'İstek',
    'debug.tab_app'             => 'Uygulama & Ortam',
    'debug.headers'             => 'BAŞLIKLAR',
    'debug.session'             => 'OTURUM',
    'debug.cookies'             => 'ÇEREZLER',
    'debug.server'              => 'SUNUCU',
    'debug.php_info'            => 'PHP Bilgisi',

    // Doğrulama
    'validation.required'           => 'Bu alan zorunludur.',
    'validation.type_mismatch'      => 'Lütfen geçerli bir :type girin.',
    'validation.minlength'          => 'En az :min karakter girmelisiniz.',
    'validation.pattern_mismatch'   => 'Lütfen istenen formatta girin.',
    'validation.accepted'           => 'Bu alanın işaretlenmesi zorunludur.',
    'validation.selection_required' => 'Lütfen bir seçim yapın.',
    'validation.string'             => ':field metin olmalıdır.',
    'validation.integer'            => ':field tam sayı olmalıdır.',
    'validation.numeric'            => ':field sayı olmalıdır.',
    'validation.boolean'            => ':field mantıksal değer olmalıdır.',
    'validation.array'              => ':field dizi olmalıdır.',
    'validation.email'              => ':field geçerli bir e-posta adresi olmalıdır.',
    'validation.url'                => ':field geçerli bir URL olmalıdır.',
    'validation.min'                => ':field en az :min olmalıdır.',
    'validation.max'                => ':field en fazla :max olmalıdır.',
    'validation.in'                 => 'Seçilen :field geçersiz.',
    'validation.confirmed'          => ':field doğrulaması eşleşmiyor.',
    'validation.regex'              => ':field biçimi geçersiz.',
];
