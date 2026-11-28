<?php

return ['dsn' => 'mysql:host=localhost;dbname=climate;charset=utf8mb4', 'user' => 'climate', 'password' => 'REPLACE_ME', 'providers' => ['tado_gen1' => ['enabled' => true, 'auth_url' => 'https://login.tado.com/oauth2/', 'api_url' => 'https://my.tado.com/api/v2/', 'client_id' => '1bb50063-6b0c-4d11-bd99-387f4a91cc46', 'scope' => 'offline_access', 'encryption_key_file' => '/etc/climate-gateway/tado.key', 'connect_timeout' => 8, 'request_timeout' => 20, 'minimum_refresh_interval' => 60, 'token_refresh_margin' => 60, 'daily_request_limit' => 90, 'allow_force_discovery' => true,]],];
