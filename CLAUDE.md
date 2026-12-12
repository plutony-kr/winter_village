# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## 프로젝트

- 겨울마을 (`winter_village`): "바이브코딩_가상의 마을". 가상의 마을을 만드는 프로젝트입니다.
- 원격 저장소: https://github.com/plutony-kr/winter_village (기본 브랜치 `main`)
- 저장소는 **공개(public)** 이므로 커밋하는 파일과 작성자 이메일은 누구나 볼 수 있습니다.
- 사용자와의 대화는 한국어로 합니다.

## 현재 상태

요구사항은 `PRD.md`가 기준입니다. 화면 5개와 API 3개를 만들어 Cafe24 AI Space에 배포했습니다(PHP + PostgreSQL, GitHub 소스). 주소와 프로젝트 ID는 계정 아이디가 들어 있어 저장소에 적지 않습니다(`list_my_projects`로 확인). 다시 배포하려면 `main`에 푸시한 뒤 Cafe24의 `external_repo` `repo_update`를 씁니다. 저장소의 모든 파일(문서·원본 그림 포함)이 웹에 공개됩니다.

## 구조와 실행

- 빌드 과정과 프레임워크가 없는 HTML/CSS/JS + PHP 8.2 + PostgreSQL이며, Cafe24 AI Space에 배포합니다.
- 화면과 API는 짝을 이룹니다: `reserve.html`↔`api/reserve.php`, `guestbook.html`↔`api/guestbook.php`, `admin.html`↔`api/admin.php`. `_`로 시작하는 PHP는 직접 부르지 않는 공통 코드입니다(`_common.php`: DB·응답·설정·표 생성, `_winter.php`: AI 답글).
- API는 `{ok, error, ...}` JSON을 돌려주고, POST는 `Content-Type: application/json`만 받습니다(CSRF 방지). 화면은 `js/common.js`의 `api()`로 부르며, 사용자 입력은 `textContent`로만 넣습니다.
- DB 표는 첫 요청 때 `create_tables()`가 만듭니다. `settings` 표가 있으면 건너뛰므로, 표 구조를 바꾸면 별도의 이전 작업이 필요합니다.
- 숙소 ID(`pension` · `cabin` · `glamping`), 이름, 1박 요금은 `_common.php`의 `LODGINGS`와 여러 HTML(`index` · `reserve` · `reviews`)에 각각 적혀 있어 함께 바꿔야 합니다. 예약 합계는 저장하지 않고 `total_price()`가 현재 요금으로 계산하므로, 요금을 바꾸면 기존 예약의 표시 금액도 바뀝니다.
- `reviews.html`의 후기는 정적인 가상 글입니다. "가상 후기" 표시를 빼지 않습니다.
- 예약 겹침과 횟수 제한은 `pg_advisory_xact_lock`(724001~724004)으로 직렬화합니다.
- 방명록 답글은 글 저장(`create`)과 답글 생성(`reply`) 두 요청으로 나뉩니다. 손님 요청은 `reply_status='pending'`인 글에 한 번만 AI를 부르고, 다시 만들기는 관리자만 합니다.
- 빌드·린트·테스트 명령은 없습니다. `index.html`은 파일을 바로 열어도 되지만, 나머지 화면은 `js/common.js`를 읽어야 하므로 앱 미리보기가 아닌 브라우저나 로컬 서버로 확인합니다. 작성 시점의 개발 PC에는 PHP, Node, Python이 없습니다.
- 화면의 그림은 원본 PNG를 변환한 `images/*.jpg`입니다. `index.html`의 숙소 카드는 `village.jpg`를 CSS 백분율로 확대해 잘라 보여 주므로, 그림을 바꾸면 `.photo-*` 값도 다시 맞춰야 합니다.
- `index.html`은 자체 스타일을 쓰고, 나머지 네 화면이 `css/style.css`를 함께 씁니다.

## 배포 제약 (Cafe24 AI Space)

- Dockerfile, docker-compose 파일을 만들지 않습니다.
- DB 접속값은 서버가 `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`(`DB_USERNAME` 아님), `DB_PASSWORD`로 주입합니다. `OPENROUTER_API_KEY`, `ADMIN_PASSWORD`는 환경변수로 직접 등록합니다. 어떤 값도 코드나 `.env`로 저장소에 넣지 않습니다.
- 파일 데이터는 `/app/user_data/`에만 보존됩니다.
