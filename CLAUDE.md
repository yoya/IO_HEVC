# IO_HEVC

HEVC (H.265) のバイトストリームを NAL ユニットに分けて解釈する PHP ライブラリ (IO_Bit に依存)。本体は [IO/HEVC.php](IO/HEVC.php) と [IO/HEVC/](IO/HEVC/)。

# 互換性

IO_HEIF が依存している (composer.json で `"yoya/io_hevc": "~1.5 || ^2.0"`)。[../IO_HEIF/IO/HEIF/HEVC.php](../IO_HEIF/IO/HEIF/HEVC.php) で次を直接使っている。

- `IO_HEVC::parse`, `getNALByType`, `getNALRawDataByType`
- `$nal->unit` と SPS のプロパティ (`pic_width_in_luma_samples`, `pic_height_in_luma_samples`, `chroma_format_idc`, `bit_depth_luma_minus8`, `bit_depth_chroma_minus8`)
- `profile_tier_level` のプロパティ (`general_profile_space`, `general_tier_flag`, `general_profile_idc`, `general_level_idc`)
- `IO_HEVC_Bit` (`input`, `incrementOffset`, `getUIBits`)

- 既存の挙動を変える修正は、依存側 (`../IO_*`) での使われ方を grep で確かめてから行う。
- 明らかなバグ修正以外で挙動が変わるもの (プロパティ名、`getNAL*` の返り値、ダンプの形式など) は、メジャーバージョンを上げて扱う。
  `ps_seq_parameter_set_id` (誤記) の名前を直すのもこれに当たる。
- `IO/HEVC/ProfleTierLevel.php` (ファイル名の誤記) は、古い require のために `IO/HEVC/ProfileTierLevel.php` を読むだけのファイルとして残している。消すのはメジャーバージョンを上げるとき。
- メジャーバージョンを上げたら、IO_HEIF の composer.json の制約も合わせて直す必要がある (IO_HEVC を先にリリースする)。

# テスト

`php tests/run.php` で回帰テストを実行する (依存なし、失敗すると終了コード 1)。
IO_Bit は vendor/ (composer install) か include_path から読む。例: `php -d include_path=.:../IO_Bit tests/run.php`。
挙動を変えたら IO_HEIF のテストも回す。例: `cd ../IO_HEIF && php -d include_path=.:../IO_Bit:../IO_HEVC:../IO_ISOBMFF:../IO_ICC tests/run.php`。
バグを直したら、ここにテストを足す。

# リリース作業

バージョン番号は指示されたものを使う。進め方は過去のリリースの形に倣い、迷う点や手順に無い気づきがあれば報告する。

1. 変更の把握
   - 手元が公開済みの状態と揃っていて、リリースに含めない変更が混じっていないことを確かめる。
   - 前回のタグから何が変わったかを、コミットの本文まで読んで把握する。
2. 動作の確認
   - `php tests/run.php` が通ることを確かめる。挙動を変えた箇所があれば、IO_HEIF で壊れないことも確かめる。
3. README の更新
   - README.md と README.en.md が、今回の変更を含めた現状を表しているか見直し、必要なら直す。両者の内容は揃える。
   - 直す必要が無ければ、そう判断したことを報告する。
   - 直したものは、バージョン番号の変更とは別のコミットにする。
4. バージョン番号の更新
   - [IO/HEVC.php](IO/HEVC.php) 冒頭の `IO_HEVC class vX.Y` を新しい番号にし、それだけのコミットにする。
   - メッセージは `vX.Y => vA.B` の形にする (例: `v1.6 => v2.0`)。
5. タグ
   - 前回と同じ形式 (`1.6` のように v なし、2 桁) でタグを打ち、ブランチと一緒に公開する。
6. GitHub リリース
   - 2.0 から、版ごとに GitHub リリースを作っている。
   - タイトルは変更の要約にし、利用者が読んで分かる言葉で書く。
7. Wiki
   - Wiki は別リポジトリ (`git@github.com:yoya/IO_HEVC.wiki.git`)。Home (紹介・インストール・ページ一覧)、Design (設計・実装詳細・既知の制限)、Usage (コード例)、API (メソッド一覧) のページがある。
   - Format (ファイル形式の解説。入門から実務までの 4 段階、図は Wiki の images/ の SVG) のページもある。形式の扱いを変えたら (読めるようになった版や拡張、直した制限など)、その記述も直す。
   - 今回の変更で古くなった記述が無いか見て、あれば直す (既知の制限に書いた不具合を直したら、その行も消す)。README と食い違わないようにする。
8. 反映の確認
   - (リリースを作ったなら) リリースが最新版として見えていること、Packagist (`yoya/io_hevc`) に新しい版が反映されていることを確かめる。

公開する文書 (コミットメッセージ、リリースノート、README、Wiki) には、`./tmp/` 由来のファイル名や中身を入れない。
