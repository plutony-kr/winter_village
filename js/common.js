// 세 화면이 함께 쓰는 도우미

/** API를 부른다. body가 있으면 JSON POST. 실패하면 화면에 보여 줄 문장을 담은 Error를 던진다. */
async function api(url, body) {
  const options = { credentials: 'same-origin', headers: { Accept: 'application/json' } };
  if (body !== undefined) {
    options.method = 'POST';
    options.headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(body);
  }

  let response, data;
  try {
    response = await fetch(url, options);
    data = await response.json();
  } catch (e) {
    throw new Error('서버에 연결할 수 없습니다. 잠시 후 다시 시도해 주세요.');
  }
  if (!response.ok || !data.ok) {
    const error = new Error(data.error || '요청을 처리하지 못했습니다.');
    error.status = response.status;
    throw error;
  }
  return data;
}

/** 요소를 만든다. 글자는 항상 textContent로 넣어 입력값이 코드로 실행되지 않게 한다. */
function el(tag, props, ...children) {
  const node = document.createElement(tag);
  Object.assign(node, props || {});
  node.append(...children.filter((c) => c !== null && c !== undefined && c !== false));
  return node;
}

/** 알림 영역에 문장을 보여 준다. 빈 문장이면 숨긴다. */
function showMessage(box, text, kind) {
  box.textContent = text || '';
  box.className = 'msg' + (kind ? ' ' + kind : '');
  box.hidden = !text;
}

/** 처음 누르면 확인 문구로 바뀌고, 4초 안에 한 번 더 누르면 실행한다. */
function confirmButton(label, confirmLabel, className, action) {
  let armed = false;
  let timer;
  const button = el('button', { type: 'button', className, textContent: label });
  button.addEventListener('click', async () => {
    if (!armed) {
      armed = true;
      button.textContent = confirmLabel;
      timer = setTimeout(() => { armed = false; button.textContent = label; }, 4000);
      return;
    }
    clearTimeout(timer);
    armed = false;
    button.disabled = true;
    try {
      await action();
    } finally {
      button.disabled = false;
      button.textContent = label;
    }
  });
  return button;
}

/** 300000 → "300,000원" */
function won(amount) {
  return `${Number(amount).toLocaleString('ko-KR')}원`;
}

/** "2026-12-24" → "2026년 12월 24일(목)" */
function formatDate(iso) {
  const [y, m, d] = iso.split('-').map(Number);
  const day = '일월화수목금토'[new Date(y, m - 1, d).getDay()];
  return `${y}년 ${m}월 ${d}일(${day})`;
}

/** "2026-12-24"에 n일을 더한다. */
function addDays(iso, n) {
  const [y, m, d] = iso.split('-').map(Number);
  return new Date(Date.UTC(y, m - 1, d + n)).toISOString().slice(0, 10);
}
