<?php

declare(strict_types=1);

namespace FileRise\Support;

final class ProBundleIntegrity
{
    // From the original Pro 1.10.0 ZIP approved by AdminController. Keep these
    // pins in core, never derive them from the writable installed directory.
    // Covers top-level PHP and Composer startup, not lazily loaded dependencies.
    private const FILES = [
        'bootstrap_pro.php' => [15728, '31e04b6835dbf5f8e1912f1e4bce6b60ccbc74748367976ec1cac3e33ae8f156'],
        'meta.php' => [401, '607f249b54fc7bf3f19e2361fa3f33a23c75e6830d2a91200668fd724c142f3a'],
        'ProAiRuntime.php' => [449604, '96d61705401268b18c6ce2f5476988e0d46c374242906bd4327522c93f7f3825'],
        'ProAudit.php' => [32895, 'a6d5774ce0c078c59d836edf0141feffe6570a67851166ce8c3b7b4977786106'],
        'ProAutomation.php' => [312903, '7c12939f1c6fe1c89f6f2e1d98425b6b0604274ccb2e37558ada16891ed085f6'],
        'ProDiskUsage.php' => [1096, 'dbbc94f2f6a815204ac9759a4a5eb59a55286eeb62dcbe391c21a2ae5adc8a3a'],
        'ProDropboxAdapter.php' => [31934, '4db76caeb3f759995a53a0e0b4f5d5b96891b553e1fe5c9ebcb15b364216099f'],
        'ProFtpAdapter.php' => [29944, '7ab84038157bee8d9046ddbb75515b91489134591551c93fcff30abf9bbf44f7'],
        'ProGDriveAdapter.php' => [41306, '2bdac66c26d3eb005a3d43b7aaa2cd19bf604820b2d1215077920ecf752ca748'],
        'ProGatewayManaged.php' => [81663, '50e8ed6df0c3bf9a920b1f2160eadab31f565e86e11eda580c8b75a33414ab40'],
        'ProGateways.php' => [28454, '4ef8ae9a33c0e585f2a0d1dba9f03eb141cfe95c1e16a7b6ec4c5f98bc2da20d'],
        'ProGroups.php' => [3079, '067c573c9f3cbd69babc094c65afa5c82abefaf70a46d11a0da01395f733d03b'],
        'ProLocalExec.php' => [13634, '5e84d3354e3f475b71db5e625ac47509fb3f5fc96ab05d373516c50ec345b160'],
        'ProMcpRuntime.php' => [41496, '4b55be1dca6ad00da392f8af58ae55dd087f38eac80c30b91ba45d9dc009d32f'],
        'ProOneDriveAdapter.php' => [38718, '8fce4401735e191fd918fd65ba95585e418bcff40496f04f86230629299cc701'],
        'ProPortalSubmissions.php' => [5161, '6808f7c71643e6b21a4963d4b3a0cd081317f862d052eb1a58001ffb5aede54c'],
        'ProPortals.php' => [4589, '11f665fe9e640f294cb59cb606d79b27868f7ac3e24d69ab930cd2c8ccd5f827'],
        'ProS3Adapter.php' => [24164, '5e53573aa81385c589658a044c6d51a9b40eafe2c53ea49151a99080d9e215f9'],
        'ProSearch.php' => [23813, 'c3b133552524415e0d1cafc828b523485b2709c5bb64e5066be2ea81446ea60e'],
        'ProSftpAdapter.php' => [15895, '7bb8ff25af65d1fe7eabe7cb0f8853caafac074db794e10aa14f1d462cd5fd27'],
        'ProSmbAdapter.php' => [22551, '8fbb16f9d25c680e0cc1010df19ca594b1622e66cf9b9cf4ad16ce3995a572fd'],
        'ProSources.php' => [34888, '8f2ce162d2d311d2abfa3e683c2cf7e0d3705dfe8088e2ecd23ca08e2a606bc0'],
        'ProWebDavAdapter.php' => [16516, '431ea724b25dac396dcc6a8bdd5e8e02eb724d380a6aa1c52ea15d49506020bc'],
        'automation_worker.php' => [5041, '04621caaea993c1a793382d7cfa5bc924ebea72b299c9151af8854c954093dd0'],
        'mcp_runtime_http.php' => [1641, '2968564b314c04eceffe71041c13cb0459da69397e50aa2ddd31283636ff9b06'],
        'pro_detach_runner.php' => [2487, '7df81d46a33bd9e2e6f3d4cc092c997233f664658f8778aae6876d9cc94a8a90'],
        'vendor/autoload.php' => [748, '2e27367f46e49be5a1c7487d478ffc9a4686a3ca9b97b9afa25cec4653c48a7b'],
        'vendor/composer/autoload_real.php' => [1672, '45209c5acb4d3d3ac2b15a98bab6a4bbfdc84a93570d2eef4d41a9e07397087d'],
        'vendor/composer/ClassLoader.php' => [16378, 'd4b2313e562edf942838ec316d983c1a3459ca67da3e5658e861200b0b3693c2'],
        'vendor/composer/platform_check.php' => [925, '0eea7e83c57183a85bac66eedc442c06e69d2b59ee5e29eedb236f81c386f881'],
        'vendor/composer/autoload_static.php' => [185031, '6c8bf8a8b24a7fd42d70c19cde1763f7c3b76562eb43cd9fe42f33a963659b22'],
        'vendor/ralouphie/getallheaders/src/getallheaders.php' => [1640, 'b2275333d82617732ad407dd55420ff16c0d0c19a5599d60aa9e1e3871d5a654'],
        'vendor/symfony/polyfill-mbstring/bootstrap.php' => [8463, '8ed6c4de6d1427bbc30b4ef11ebf0e274b9791e07f45420280e3064567e599ac'],
        'vendor/symfony/deprecation-contracts/function.php' => [1014, '7b613b9e9473ab25c57052225446644319d4cfc18fb757921d827c278feadeb1'],
        'vendor/symfony/polyfill-ctype/bootstrap.php' => [1600, 'df3a3ec4b85eb857e59297b6dd6b95245bc30bdb725bf947b20a819256abe052'],
        'vendor/guzzlehttp/guzzle/src/functions_include.php' => [160, '188619ae14fd7457f450a02fba9f4ab58ef3fd2eccf90ee5e0d39b2b6078480a'],
        'vendor/mtdowling/jmespath.php/src/JmesPath.php' => [373, '20677c3a93cd539917968af7ba1c0f2ff0ae4f213f8730642a16e5200ddfe446'],
        'vendor/aws/aws-sdk-php/src/functions.php' => [14318, '36a46416f5d6a7a1aa17590472f098e423959496fe637591ab3495555b5f772c'],
        'vendor/symfony/polyfill-mbstring/bootstrap80.php' => [10014, '8b6b532ab0612304faa1160e39e277e958735c8eaf72b69f11a09d401cdaf6e0'],
        'vendor/symfony/polyfill-ctype/bootstrap80.php' => [1650, '70d2aefe3acf588d9bb58fe5935272a486a0fbcdd8d2a443fe82a453703aba7c'],
        'vendor/guzzlehttp/guzzle/src/functions.php' => [5676, '7df2400c7e56b5b87c3be5d0764866848397e096cf2c19a391af1cc4f94b5cbd'],
    ];

    public static function verify(string $directory): bool
    {
        $root = realpath($directory);
        if ($root === false || !is_dir($root)) {
            return false;
        }

        foreach (self::FILES as $relative => [$size, $digest]) {
            $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $stat = @lstat($path);
            if (
                $stat === false || ($stat['mode'] & 0170000) !== 0100000
                || $stat['size'] !== $size || realpath($path) !== $path
            ) {
                return false;
            }

            // Bound reads to the known release size. Use accelerated SHA-256 when available.
            $data = @file_get_contents($path, false, null, 0, $size + 1);
            if ($data === false || strlen($data) !== $size) {
                return false;
            }
            $actual = function_exists('openssl_digest') ? openssl_digest($data, 'sha256') : hash('sha256', $data);
            if ($actual !== $digest) {
                return false;
            }
        }
        return true;
    }
}
