# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## 프로젝트

- 겨울마을 (`winter_village`): "바이브코딩_가상의 마을". 가상의 마을을 만드는 프로젝트입니다.
- 원격 저장소: https://github.com/plutony-kr/winter_village (기본 브랜치 `main`)
- 저장소는 **공개(public)** 이므로 커밋하는 파일과 작성자 이메일은 누구나 볼 수 있습니다.
- 사용자와의 대화는 한국어로 합니다.

## 현재 상태

요구사항은 `PRD.md`가 기준입니다. 메인 화면(`index.html`)만 만들었고, `guestbook.html` · `reserve.html` · `admin.html`과 `api/`의 PHP는 아직 없습니다. 메인 화면의 링크는 이 파일 이름들을 가리킵니다(`reserve.html?lodging=pension|cabin|glamping`, `reserve.html#check`).

## 구조와 실행

- 빌드 과정과 프레임워크가 없는 HTML/CSS/JS + PHP 8.2 + PostgreSQL이며, Cafe24 AI Space에 배포합니다.
- 빌드·린트·테스트 명령은 없습니다. 정적 화면은 HTML 파일을 브라우저로 열어 확인합니다. 작성 시점의 개발 PC에는 PHP, Node, Python이 없습니다.
- 그림은 `images/village.jpg` 한 장을 씁니다(원본 PNG를 변환한 것). `index.html`의 숙소 카드는 이 그림을 CSS 백분율로 확대해 잘라 보여 주므로, 그림을 바꾸면 `.photo-*` 값도 다시 맞춰야 합니다.

## 배포 제약 (Cafe24 AI Space)

- Dockerfile, docker-compose 파일을 만들지 않습니다.
- DB 접속값은 서버가 `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`(`DB_USERNAME` 아님), `DB_PASSWORD`로 주입합니다. `OPENROUTER_API_KEY`, `ADMIN_PASSWORD`는 환경변수로 직접 등록합니다. 어떤 값도 코드나 `.env`로 저장소에 넣지 않습니다.
- 파일 데이터는 `/app/user_data/`에만 보존됩니다.
