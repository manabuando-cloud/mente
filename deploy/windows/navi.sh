#!/usr/bin/env bash
# 設備トラブルナビ Windows PC 運用スクリプト（WSL2 の Ubuntu の中で実行する）
#
#   ./deploy/windows/navi.sh setup                … 初回: Docker Engine を入れて .env を作り、起動する
#   ./deploy/windows/navi.sh update               … 最新版に更新（バックアップ → git pull → 作り直して再起動）
#                                                    バックアップできないときは止まる。取らずに進めるなら update --no-backup
#   ./deploy/windows/navi.sh status               … 動いているか確認
#   ./deploy/windows/navi.sh logs                 … ログを見る（Ctrl+C で終了）
#   ./deploy/windows/navi.sh import <Windowsのフォルダ>  … 旧GAS版のCSVを取り込む（例: /mnt/c/Users/ando/Desktop/移行）
#   ./deploy/windows/navi.sh artisan <コマンド...>  … 任意の artisan コマンド（例: navi:test-slack）
#   ./deploy/windows/navi.sh backup               … 今すぐバックアップ（毎日 1:30 にも自動で実行）
set -euo pipefail
cd "$(dirname "$0")"

compose() {
  local profiles=()
  grep -qE '^TUNNEL_TOKEN=.+' .env 2>/dev/null && profiles+=(--profile tunnel)
  grep -qE '^NGROK_AUTHTOKEN=.+' .env 2>/dev/null && profiles+=(--profile ngrok)
  docker compose "${profiles[@]}" "$@"
}

setup() {
  if ! grep -qi microsoft /proc/version 2>/dev/null; then
    echo "※ WSL の外で実行しています（Linux サーバーでもそのまま使えます）"
  fi

  if ! grep -q '^systemd=true' /etc/wsl.conf 2>/dev/null && grep -qi microsoft /proc/version 2>/dev/null; then
    echo "== WSL で systemd を有効にします（Docker を自動起動するため）"
    printf '[boot]\nsystemd=true\n' | sudo tee /etc/wsl.conf >/dev/null
    echo "   Windows の PowerShell で「wsl --shutdown」を実行し、もう一度 Ubuntu を開いてからこのコマンドを再実行してください"
    exit 0
  fi

  if ! command -v docker >/dev/null; then
    echo "== Docker Engine をインストールします（無料・Docker Desktop は使いません）"
    curl -fsSL https://get.docker.com | sudo sh
    sudo usermod -aG docker "$USER"
    sudo systemctl enable --now docker
    echo "   ユーザーを docker グループに追加しました。Ubuntu を開き直してからこのコマンドを再実行してください"
    exit 0
  fi

  if ! docker info >/dev/null 2>&1; then
    if ! id -nG | grep -qw docker; then
      echo "※ docker グループの設定がまだ反映されていません。"
      echo "   Windows の PowerShell で「wsl --shutdown」を実行し、もう一度 Ubuntu を開いてからこのコマンドを再実行してください"
    else
      echo "※ Docker が起動していません。「sudo systemctl start docker」を実行してから再実行してください"
    fi
    exit 1
  fi

  if [ ! -f .env ]; then
    echo "== 設定ファイル deploy/windows/.env を作ります"
    cp env.example .env
    sed -i "s#^APP_KEY=.*#APP_KEY=base64:$(head -c 32 /dev/urandom | base64)#" .env
    # open モードに切り替えたとき用の管理者パスコード（Google ログインでは使わない）
    sed -i "s#^NAVI_ADMIN_PASSCODE=.*#NAVI_ADMIN_PASSCODE=$(head -c 24 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 10)#" .env
    echo "   Google ログインの設定（GOOGLE_CLIENT_ID など）と Gemini のキーは .env を編集して入れてください:"
    echo "     nano ~/setsubi-navi/deploy/windows/.env   （手順書 docs/deploy-windows.md の 3〜5章）"
  fi
  mkdir -p secrets
  local backup_dir
  backup_dir="$(grep -E '^BACKUP_DIR=' .env | cut -d= -f2-)"
  mkdir -p "${backup_dir:-/mnt/c/setsubi-navi-backup}"

  echo "== ビルドして起動します（初回は10分ほどかかります）"
  compose up -d --build
  status
  local port
  port="$(grep -E '^APP_PORT=' .env | cut -d= -f2- || true)"
  echo
  echo "このPCのブラウザで http://localhost:${port:-8080} を開いてください"
}

update() {
  # 更新でDBの形が変わることがあるので、先にバックアップを取る
  if [ "${1:-}" != "--no-backup" ] && [ -n "$(compose ps -q --status running app)" ]; then
    echo "== 更新の前にバックアップを取ります"
    if ! compose exec -T app php artisan navi:backup; then
      echo "※ バックアップに失敗したので、更新を中止しました。上のエラーを確認してください"
      echo "   バックアップなしで進める場合: ./deploy/windows/navi.sh update --no-backup"
      exit 1
    fi
  fi
  git -C ../.. pull --ff-only
  compose up -d --build
  # 置き換わって使われなくなった、このアプリの古いイメージを消す（ディスクを圧迫しないように）
  docker image prune -f --filter label=com.docker.compose.project=setsubi-navi >/dev/null || true
  status
}

status() {
  compose ps --format 'table {{.Service}}\t{{.Status}}'
}

case "${1:-}" in
  setup) setup ;;
  update) update "${2:-}" ;;
  status) status ;;
  logs) compose logs -f --tail=100 ;;
  backup) compose exec app php artisan navi:backup ;;
  artisan) shift; compose exec app php artisan "$@" ;;
  import)
    dir="${2:?取り込むCSVのあるフォルダを指定してください（例: /mnt/c/Users/you/Desktop/移行）}"
    run() { compose run --rm -T -v "${dir}:/import:ro" app php artisan "$@"; }
    [ -f "$dir/設備マスタ一覧.csv" ] && run navi:import --soft=/import/設備マスタ一覧.csv
    [ -f "$dir/Cases.csv" ] && run navi:import --cases=/import/Cases.csv
    [ -f "$dir/PendingCases.csv" ] && run navi:import --pending=/import/PendingCases.csv
    [ -f "$dir/AiConsultations.csv" ] && run navi:import --consultations=/import/AiConsultations.csv
    [ -f "$dir/Ratings.csv" ] && run navi:import --ratings=/import/Ratings.csv
    echo "== Drive の機械フォルダから機種マスタを補完"
    compose exec -T app php artisan navi:sync-drive-machines || echo "（Drive が未設定なら後で ./deploy/windows/navi.sh artisan navi:sync-drive-machines）"
    ;;
  *) sed -n '2,12p' "$0"; exit 1 ;;
esac
