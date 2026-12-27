[English](README.md) | 日本語

# Takumi Watchdog

**WordPress のサイトを中から見張り、問題が起きたときだけ管理者に知らせるプラグインです。表示できないページ、PHP の致命的エラー、止まった WP-Cron、送れなくなったメール、期限が近い証明書、書き換えられたコアファイルなどを調べます。知らせるのは、1つの問題につき1回と、直ったときの1回。アカウントの登録も、外部のサービスも要りません。**

[問題を報告](https://github.com/moriyama-dev/takumi-watchdog/issues/new?labels=bug) · [要望を伝える](https://github.com/moriyama-dev/takumi-watchdog/issues/new?labels=enhancement) · [Issues](https://github.com/moriyama-dev/takumi-watchdog/issues)

![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat&logo=php&logoColor=white)
![WordPress](https://img.shields.io/badge/WordPress-6.7%2B-21759B?style=flat&logo=wordpress&logoColor=white)
![License](https://img.shields.io/badge/License-GPLv2-blue?style=flat)
![Version](https://img.shields.io/badge/version-0.1.0-green?style=flat)

> 管理画面とお知らせの文面は、いまのところ英語だけです（翻訳できる作りにはなっています）。この README では、画面に出る英語の名前を括弧で添えています。

---

## 作った理由

サイトは、たいてい静かに壊れます。プラグインを更新したら、あるページだけ致命的エラーになった。WP-Cron が止まって、予約投稿が公開されないままになっている。問い合わせフォームのメールが出ていかなくなった。日曜日に証明書の期限が切れた。ダッシュボードには何も出ないので、持ち主が気づくのは、何日かあとにお客さんから言われたときです。

気づけたはずの道具は、だいたい2種類あります。外から見る死活監視のサービスは、トップページが返ってくるかどうかしか見ません。サイトの中で動く監視プラグインはもっと多くを見ますが、そのサービスのアカウントが要ったり、何も起きていない日にも毎日レポートを送ってきたり、同じお知らせを止めるまで繰り返したりするものが多いです。

Takumi Watchdog は、その素朴な版です。5分ごとにサイトを中から調べ、伝えることができるまでは何も送りません。

## お知らせの例

```text
Subject: [Example Shop] Problem: The HTTPS certificate expires in 2 days (December 27, 2026)

Takumi Watchdog, watching https://example.com/

NEW PROBLEMS
------------
[CRITICAL] The HTTPS certificate expires in 2 days (December 27, 2026)
Since: December 25, 2026 10:45 pm

After that day, browsers show visitors a full-page security warning instead of the site.

What to do: Ask your host, or whoever set up HTTPS for the site, to renew the
certificate. If it is renewed automatically (Let's Encrypt), the renewal is failing:
the host's control panel usually says why.
```

何が起きたか、いつからか、放っておくとどうなるか、次に何をすればよいか。この4つを書きます。装飾のないテキストなので、どのメールソフトでもチャットでも同じように読めます。

## 調べること

| | 検査（画面の名前） | 問題とみなすとき |
|---|---|---|
| **サイトは表示できているか** | ページ（Pages） | トップページか、自分で登録したページが、エラーを返す・真っ白・PHP のエラーが出ている・リダイレクトが終わらない・時間切れ・「必ずあるはず」と指定した文言が無い。2回続いたとき |
| | 速度（Speed） | トップページの応答が、決めた秒数（初期値は5秒）より遅い。3回続いたとき |
| | PHP のエラー（PHP errors） | 致命的エラーでページが止まった。どのページ、どの訪問者でも、起きた時点で記録します。ファイル・行・原因のプラグインかテーマも分かります |
| **サイトは仕事をしているか** | 予定された処理（Scheduled tasks） | WP-Cron が動いていない。遅れている処理の名前も出します |
| | 予約投稿（Scheduled posts） | 公開の日時を過ぎたのに、公開されていない |
| | メール（Email） | WordPress が「送信に失敗した」と報告し、そのあと1通も出ていない |
| **もうすぐ壊れるものは無いか** | HTTPS の証明書（HTTPS certificate） | 期限まで14日以内（3日以内は「重大」） |
| | ディスクの空き（Disk space） | 空きが 1 GB 未満（250 MB 未満は「重大」）。uploads フォルダーに書き込めないとき |
| | テーマ（Theme） | 有効なテーマか、その親テーマが、無い・壊れている |
| | 更新（Updates） | 更新が、決めた日数（初期値は14日）を超えて待たされている。サイトが更新の確認をしなくなった |
| **あってはいけないものは無いか** | 公開を止められたプラグイン（Closed plugins） | 入っているプラグインが WordPress.org で閉鎖された。有効なプラグインで、理由がセキュリティの問題のときは「重大」 |
| | 放置されたプラグイン（Abandoned plugins） | 有効なプラグインが2年間更新されていない。画面には出しますが、初期設定ではお知らせを送りません |
| | WordPress のファイル（WordPress files） | コアのファイルが、WordPress.org が公開しているチェックサムと違う。`wp-admin` と `wp-includes` に、WordPress のものではない PHP ファイルがある |
| | uploads フォルダー（Uploads folder） | uploads フォルダーに PHP ファイルがある |
| | 検索エンジン（Search engines） | 本番のサイトで「検索エンジンがサイトをインデックスしないようにする」にチェックが入っている |
| | サイトヘルス（Site Health） | WordPress 自身のサイトヘルスが「致命的」と判定したもののうち、上の検査に含まれないもの |

不具合ではないけれど、持ち主がその日のうちに知っておきたい変更も知らせます。

- 管理者のアカウントが新しく作られた、または既存のアカウントが管理者になった
- サイトの管理者メールアドレスが変えられた（このお知らせは、**変更前の**アドレスにも送ります）
- サイトのアドレス（URL）が変えられた
- だれも停止していないのに、プラグインが無効になった（プラグインの更新に失敗すると、WordPress が自動で無効にします）。有効なはずのプラグインのファイルが無くなった
- だれも切り替えていないのに、テーマが変わった

## お知らせの決まり

このプラグインの芯にある決まりは、**「お知らせが届いたら、何かが変わっている」**です。

- 1つの問題を知らせるのは1回です。もう一度知らせるのは、「警告」が「重大」になったときと、同じ検査が新しいものを見つけたとき（書き換えられたファイルがもう1つ、閉鎖されたプラグインがもう1つ、など）だけです
- 直ったら、「直りました」を1回送ります（オフにできます）
- 直らないままの問題は、7日ごとにもう一度知らせます。日数は変えられ、0 にすると知らせません
- どのお知らせにも、ほかに開いたままの問題を並べます。最後に届いた1通を見れば、全体が分かります
- 一瞬だけ失敗することがある検査は、続けて失敗してから問題として扱います
- お知らせは検査ごとにオフにできます。オフにしても検査は続け、画面には出します
- お知らせのメールが送れなかったときは、取っておいて送り直します。Webhook には、メールの成否に関係なく送ります

## サイトがまるごと落ちたとき

プラグインは WordPress の中で動きます。サーバーが止まったり、データベースにつながらなくなったりすると、プラグインも動かないので、自分では何も送れません。そのときに外から気づけるように、2つの仕組みがあります。どちらも、このプラグインのためのアカウントは要りません。

**ハートビート（Heartbeat）。** アドレスを1つ設定すると、検査が終わるたびに（およそ5分ごとに）、サイトがそのアドレスへリクエストを送ります。「ハートビート」や「ping」の監視がある Healthchecks.io、Uptime Kuma、Better Stack などは、リクエストが来なくなると知らせてくれます。「重大」な問題が開いているあいだはハートビートを止める、という設定もできます。そうすると、同じサービスがその問題も知らせてくれます。

**状態のアドレス（Status address）。** サイトの中の、自分だけが知っているアドレスです。死活監視のサービスに、トップページの代わりにこれを見させます。

```text
GET https://example.com/wp-json/takumi-watchdog/v1/status?key=…

HTTP/1.1 503 Service Unavailable
Cache-Control: no-store

{
  "status": "critical",
  "site": "https://example.com/",
  "checked": "2026-12-25T22:45:46+00:00",
  "age": 116,
  "stale": false,
  "problems": [
    {
      "check": "certificate",
      "status": "critical",
      "summary": "The HTTPS certificate expires in 2 days (December 27, 2026)",
      "since": "2026-12-25T22:45:46+00:00"
    }
  ]
}
```

問題が無ければ `200`、「重大」な問題が開いていれば `503`、サイトが落ちていれば何も返りません。キーは長いランダムな文字列で、設定画面でいつでも作り直せます。

## WP-Cron に頼りきらない

「WP-Cron が止まっています」と知らせるプラグインが、WP-Cron に頼っていたら、知らせることができません。

1. ふだんは、WP-Cron のイベントが5分ごとに検査を始めます
2. 検査が20分ほど行われていないと、次にだれかがサイトを訪れたときに、別のバックグラウンドのリクエストで検査を始めます
3. それもできないとき（サイトが自分自身にリクエストを送れないサーバーがあります）は、訪問者のリクエストの最後に、短い検査をします。時間のかかる検査は、このときは省きます

どの方法で始まったかは、設定画面に出ます。WP-Cron 以外で始まったときは、「予定された処理（Scheduled tasks）」の検査がそれを知らせます。

PHP の致命的エラーは、次の検査を待ちません。このプラグインはほかのプラグインより先に読み込まれ、止まったリクエストの中でエラーを捕まえて、その場でお知らせを送ります（多くても15分に1回）。

## 動作に必要なもの

- WordPress 6.7 以降、PHP 7.4 以降
- マルチサイトではないこと（いまの版は、マルチサイトでは有効化を止めます）

## インストール

### WordPress.org から（掲載されたら、これがいちばん簡単で、自動で更新されます）

まだ掲載されていません。掲載されたら、**プラグイン → 新規プラグインを追加** で「Takumi Watchdog」を検索し、**今すぐインストール**、**有効化** の順に押します。そのあとの更新は WordPress が行います。

### GitHub から（いまはこちら）

1. このページの **Code → Download ZIP** で、最新のコードをダウンロードします
2. 展開して、フォルダーの名前を `takumi-watchdog-main` から `takumi-watchdog` に変えます
3. そのフォルダーをもう一度 zip にして、WordPress の **プラグイン → 新規プラグインを追加 → プラグインのアップロード** で選び、**今すぐインストール**、**有効化** の順に押します

サーバーに SSH で入れて WP-CLI が使えるなら、次の方法のほうが更新が楽です。

```bash
cd wp-content/plugins
git clone https://github.com/moriyama-dev/takumi-watchdog.git
wp plugin activate takumi-watchdog

# あとで更新するとき
cd wp-content/plugins/takumi-watchdog && git pull
```

GitHub から入れたプラグインは、自動では更新されません。

## 使い始める

設定しなくても動きます。有効化すると数分のうちに検査が始まり、お知らせはサイトの管理者メールアドレスに届きます。

**設定 → Takumi Watchdog** で、次の4つだけ見ておくと安心です。2分ほどで済みます。

1. **Send a test alert**（試しのお知らせを送る）を押して、届くことを確かめます。迷惑メールに入るお知らせは、届いていないのと同じです
2. サイトにとって大事なページ（問い合わせフォーム、購入の画面など）のパスを、1行に1つずつ足します。表示の中身まで確かめたいときは、縦棒と、そのページに必ずある文言を続けます。例: `/contact/ | 送信する`
3. チャットで受け取りたいとき（または、メールと両方で受け取りたいとき）は、Webhook を足します。サイトがメールを送れなくなっても、Webhook は届きます
4. 状態のアドレスかハートビートのアドレスを、サイトの外の監視サービスに登録します

## 設定

| 設定（画面の名前） | 初期値 | |
|---|---|---|
| メールアドレス（Email addresses） | サイトの管理者メールアドレス | 5件まで。1行に1件 |
| Webhook | なし | Slack・Discord・Google Chat の受信用 Webhook（アドレスで見分けます）、ntfy のトピック（プレーンテキストを選びます）、そのほか POST を受け取れるもの |
| 問題が終わったとき（When a problem ends） | 「直りました」を送る | |
| 問題が続いているあいだ（While a problem stays open） | 7日ごとにもう一度知らせる | 0 で知らせない |
| トップページ以外のページ（Pages besides the home page） | なし | 5件まで。ページに必ずある文言も指定できます |
| 遅い（Slow） | 5秒を超えることが3回続いたとき | |
| 更新（Updates） | 14日待たされたら「遅れている」 | |
| お知らせを送る検査（Send alerts for） | 「Abandoned plugins」以外の全部 | |
| ハートビート（Heartbeat） | なし | 「重大」な問題があるあいだは止める、という設定もあります |
| 状態のアドレス（Status address） | 有効化のときに作られる | キーはいつでも作り直せます |

Slack・Discord・Google Chat 以外の送り先には、次の JSON を送ります。

```json
{
  "title": "[Example Shop] Problem: Only 500 MB of disk space left",
  "text": "…メールと同じ本文…",
  "site": "https://example.com/",
  "url": "https://example.com/wp-admin/options-general.php?page=takumi-watchdog",
  "status": "warning",
  "problems": [ { "check": "disk", "status": "warning", "summary": "Only 500 MB of disk space left" } ],
  "resolved": [],
  "events": []
}
```

## WP-CLI

```bash
wp takumi-watchdog status                  # それぞれの検査が、最後に何を見つけたかと、その時刻（サイトの時刻）
wp takumi-watchdog status --format=json
wp takumi-watchdog check                   # いますぐ全部の検査をする。お知らせもいつもどおり送る
wp takumi-watchdog check pages certificate # 指定した検査だけ
wp takumi-watchdog check --due             # 順番が来ている検査だけ
wp takumi-watchdog test                    # 全部のメールアドレスと Webhook に、試しのお知らせを送る
```

`check` は、「重大」な問題が開いているあいだ、終了コード 2 を返します。デプロイのスクリプトの最後に置いたり、WP-Cron の代わりにサーバーの cron から動かしたりできます。

```cron
*/5 * * * * cd /var/www/example.com && wp takumi-watchdog check --due --quiet
```

## 開発者向け

検査は、小さなクラス1つです。`tkwatchdog_checks` フィルターで自分の検査を足すと、最初からある検査と同じ扱いになります（実行の間隔、「知らせるのは1回」、再通知、設定画面の行、お知らせのオン・オフ）。

```php
add_filter( 'tkwatchdog_checks', function ( $checks ) {
	$checks[] = new class() extends TKWatchdog_Check {
		public function id() {
			return 'orders_stalled';
		}

		public function label() {
			return 'Orders';
		}

		public function description() {
			return 'The shop took an order in the last two days.';
		}

		public function interval() {
			return HOUR_IN_SECONDS;
		}

		public function run() {
			$last = (int) get_option( 'myshop_last_order_time' );
			if ( $last > time() - 2 * DAY_IN_SECONDS ) {
				return $this->ok( 'Orders are coming in.' );
			}
			return $this->problem(
				self::WARNING,
				'No order for two days',
				'The last order came in on ' . $this->when( $last ) . '.',
				'Place a test order to see whether the checkout still works.'
			);
		}
	};
	return $checks;
} );
```

ほかのフィルター:

```php
// A folder in uploads where a plugin legitimately keeps PHP files.
add_filter( 'tkwatchdog_uploads_php_ignore', function ( $paths ) {
	$paths[] = 'some-plugin/cache/';
	return $paths;
} );

// Site Health tests whose critical results should not raise an alert.
add_filter( 'tkwatchdog_site_health_skip', function ( $tests ) {
	$tests[] = 'persistent_object_cache';
	return $tests;
} );

// The certificate is ended somewhere PHP cannot see (a proxy, a load balancer):
// say when it expires, as a Unix timestamp.
add_filter( 'tkwatchdog_certificate_expires', function ( $expires, $host ) {
	return strtotime( '2027-03-01 00:00:00 UTC' );
}, 10, 2 );

// Free disk space in bytes, where disk_free_space() is disabled or wrong.
add_filter( 'tkwatchdog_disk_free', function ( $free ) {
	return 12 * GB_IN_BYTES;
} );
```

上から順に、uploads の中でプラグインが正当に PHP ファイルを置くフォルダーを除外する、サイトヘルスの特定のテストをお知らせの対象から外す、PHP から証明書が見えない構成（プロキシやロードバランサーの手前で HTTPS が終わる）で期限を教える、`disk_free_space()` が使えないサーバーで空き容量を教える、ためのものです。

## テスト

`bin/dev-site.sh` が、使い捨ての WordPress と MySQL を Docker で立てて（`127.0.0.1` だけで受けます）、HTTP と WP-CLI でテストを通しで走らせます。

```bash
bin/dev-site.sh up      # WordPress 7.2、PHP 8.3、MySQL 8.0
bin/dev-site.sh test    # 通しのテスト 354 件
bin/dev-site.sh check   # Plugin Check と debug.log
bin/dev-site.sh down    # 作ったものを全部消す
```

テストでは、わざとサイトを壊して、プラグインが何を送るかを読みます。テスト用の小さな must-use プラグインが、好きなページを真っ白・遅い・500 にする、本物の致命的エラーを起こす、メールを失敗させる、WordPress.org の代わりに答える、保存してある時刻を何時間・何日も前にずらす、ということをします。メールと Webhook のリクエストは全部ログに書き出し、テストがそれを読みます。いちばん大事で、いちばん間違えやすい決まりを確かめるためです。1つの問題に1通、途中では送らない、悪化したときだけもう1通、決めた日数が過ぎたら再通知、「直りました」は知らせた問題にだけ送る。そして、WP-Cron を止め、サイトが自分にリクエストを送れない状態にしても、検査が続くこと。

テストで確かめていないもの: 本物の Slack・Discord・ntfy への到着（送るリクエストの中身までは確かめています）、HTTPS の本物の証明書の読み取り（テスト用のサイトは HTTP です）、Windows のサーバー。

## この版に無いもの

- マルチサイト
- プラグインとテーマのファイルの検査（調べるのは、コアのファイルと uploads フォルダーです）
- 稼働率の統計と、長い期間の履歴（設定画面に出るのは最近の記録だけです）
- 画面の翻訳（翻訳できる作りにはなっていますが、同梱しているのは英語だけです）

## アンインストール

無効化すると、検査が止まります。削除すると、設定・履歴・予定された処理が消えます。データベースには何も残りません。

## プライバシー

このプラグインには、専用のサービスがありません。作者には何も送りません。通信する相手は次のとおりです。

- **WordPress.org**: 入っているプラグインがまだ掲載されているかを尋ねます（送るのはプラグインのスラッグ。1回の検査で数件ずつ、3日ごと）。お使いの WordPress の版のチェックサムも取得します（1日1回）。どちらも、WordPress 自身がほかの場面で行っている問い合わせです
- **自分で設定した Webhook とハートビートのアドレス**（設定したときだけ）
- **自分のサイト**: 訪問者と同じようにページを読み込むためと、証明書を読むため

訪問者についての情報は、集めませんし、どこにも送りません。

## ライセンス

GPL v2 以降。[LICENSE](LICENSE) を見てください。
