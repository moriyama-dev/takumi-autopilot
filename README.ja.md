[English](README.md) | 日本語

# Takumi Autopilot — 復元点と自動ロールバックつきの自動更新

**WordPress 本体・プラグイン・テーマ・翻訳を、すべて自動で更新します。更新の前に復元点を作り、更新のたびにサイトを確かめ、壊れたら自動で元に戻します。メールが届くのは、問題があったときだけです。**

[問題を報告](https://github.com/moriyama-dev/takumi-autopilot/issues/new?labels=bug) · [要望を伝える](https://github.com/moriyama-dev/takumi-autopilot/issues/new?labels=enhancement) · [Issues](https://github.com/moriyama-dev/takumi-autopilot/issues)

![PHP](https://img.shields.io/badge/PHP-7.4%2B-777BB4?style=flat&logo=php&logoColor=white)
![WordPress](https://img.shields.io/badge/WordPress-6.7%2B-21759B?style=flat&logo=wordpress&logoColor=white)
![License](https://img.shields.io/badge/License-GPLv2-blue?style=flat)
![Version](https://img.shields.io/badge/version-0.1.0-green?style=flat)

---

## 作った理由

「自動で更新する」とうたうプラグインはたくさんあります。けれど実際には、どこかが取り残されます。WordPress の大型更新、テーマ、前回サイトを壊したので手で止めたプラグイン。そして更新でサイトが壊れたら、元に戻すのは結局だれかの仕事です。

Takumi Autopilot の決まりは1つです。**元に戻せると確かめられた更新だけを始め、サイトが壊れたら自動で元に戻す。**

## 1回の実行でやること

| 段階 | 内容 |
|---|---|
| 安全確認 | このサーバーで確実に元に戻せるか。設定から推測せず、使い捨ての小さな試しで実際に確かめます。戻せないなら何も更新せず、WordPress 本体の自動更新に任せたままにします。 |
| 更新前の確認 | トップページ、最新の投稿、ログイン画面、REST API、管理画面（管理者としてログインした状態）。すでに壊れているサイトは更新しません。 |
| メンテナンス表示 | 訪問者には HTTP 503（`Retry-After` 付き）を返します。訪問者の操作が巻き戻しで消えることはありません。 |
| 復元点 | 全テーブルを同じデータベースの中に複製します。更新で書き換わるフォルダーも複製します（プラグインとテーマは、できればハードリンクにするので容量を使いません）。 |
| 更新 → 確認のくり返し | 1つずつ、WordPress 本体の更新の仕組みで入れ、そのたびに同じ確認をします。 |
| 巻き戻し | データベースは `RENAME TABLE` を1文で（全部が一度に入れ替わります）、フォルダーは `rename()` で戻します。壊した更新は、新しい版が出るまで保留にし、ほかの更新は、それを除いてやり直します。 |
| 終了 | 復元点を消して、訪問者を戻します。気にしてほしいことがあったときだけ、メールを1通送ります。 |

## WordPress 本体だけでは捕まえられないもの

WordPress 6.6 からは、プラグインの自動更新の直後にトップページで Fatal error が出ると、WordPress がそのプラグインのファイルを元に戻します。Takumi Autopilot はその同じ更新の仕組みを使い、次を足します。

- **データベース**: 壊れた更新がすでに書き換えたテーブルや設定も元に戻します
- **本体・テーマ・翻訳**: プラグインだけではありません
- **管理画面・ログイン画面・REST API・最新の投稿**: トップページだけではありません
- **保留**: 壊れた版だけを止めて、残りの更新は最後まで進めます

## インストール

### WordPress.org から（掲載後。いちばん簡単で、プラグイン自身も自動で更新されます）

まだ掲載されていません。掲載後は、**プラグイン → 新規プラグインを追加** で「Takumi Autopilot」を検索し、**今すぐインストール** → **有効化** です。その後は、WordPress がこのプラグイン自身を自動で更新します。

### GitHub から（今はこちら）

1. このページの **Code → Download ZIP** で最新のコードをダウンロードします。
2. 展開して、フォルダー名を `takumi-autopilot-main` から `takumi-autopilot` に変えます。
3. そのフォルダーを zip にまとめ直し、WordPress の **プラグイン → 新規プラグインを追加 → プラグインのアップロード** で選んで、**今すぐインストール** → **有効化** します。

サーバーで WP-CLI が使える場合:

```bash
cd wp-content/plugins
git clone https://github.com/moriyama-dev/takumi-autopilot.git
wp plugin activate takumi-autopilot
```

GitHub から入れた場合、プラグイン自身は自動では更新されません。更新するときは、もう一度ダウンロードするか `git pull` してください。

### 有効化したあと

設定は要りません。毎晩 3:00（サイトの時刻）に更新します。**ツール → Takumi Autopilot** で、今の状態を見たり、時刻と通知先のメールアドレスを変えたりできます。

いちばん確実に動かすには、サイトへのアクセスに頼らず、サーバーの cron から呼びます。

```bash
# 毎晩 3:00
0 3 * * * cd /path/to/wordpress && wp takumi-autopilot run --quiet
```

## コマンド

| コマンド | 内容 |
|---|---|
| `wp takumi-autopilot run` | 今すぐ実行して、終わるまで待ちます。巻き戻しがあったときは終了コード 1 を返します。 |
| `wp takumi-autopilot check` | 何を更新するかの一覧、安全確認、健康診断を表示します。何も変えません。 |
| `wp takumi-autopilot held` | 保留中の更新を一覧にします。 |
| `wp takumi-autopilot release <key>` | 保留を解いて、次の実行でもう一度試させます。 |

## できないこと

- サイトの外で起きたことは戻せません（受け取った支払い、送ったメール、ほかのサービスへの通知）。
- `wp-config.php`、PHP の版、サーバーの設定には触りません。
- マルチサイトにはまだ対応していません。
- サーバーの外にデータを送りません。復元点はサイトの隣に置き、実行が終わると消します。

## 開発

```bash
bin/dev-site.sh up      # Docker で WordPress と MySQL を起動（127.0.0.1:18082）
bin/dev-site.sh test    # 更新すると壊れるように作ったプラグインでの通しの試験
bin/dev-site.sh check   # Plugin Check と debug.log の確認
bin/dev-site.sh down    # コンテナとボリュームを消す
```

試験では3つの試験用プラグインを入れ、それぞれに 2.0.0 の更新を用意します。問題のないもの、データベースを書き換えてから Fatal error で止まるもの、管理画面だけを壊すもの、の3つです。問題のない更新だけが残ること、データベースの変更も戻ること、途中で止まった実行を次のアクセスが巻き戻すこと、何も残らないことを確かめます。

## ライセンス

GPLv2 以降。

開発: Yoshiro Moriyama、[Takumi Web Services](https://takumi.ca)（カナダ・トロント）
