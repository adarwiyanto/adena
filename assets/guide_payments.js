const guideName = document.getElementById('guide-name');
const guideOptions = document.getElementById('guide-options');
const guideNote = document.getElementById('guide-note');
const guideNames = JSON.parse(document.getElementById('guide-names').textContent);
const normalizeGuide = (name) => name.trim().replace(/\s+/g, ' ').toLowerCase();

function suggestGuides() {
  const query = normalizeGuide(guideName.value);
  const exact = guideNames.some((name) => normalizeGuide(name) === query);
  const matches = query && !exact
    ? guideNames.filter((name) => normalizeGuide(name).includes(query)).slice(0, 8)
    : [];
  guideOptions.replaceChildren(...matches.map((name) => new Option(name, name)));
  guideOptions.hidden = matches.length === 0;
  guideNote.hidden = !query || exact || matches.length > 0;
}

function selectGuide() {
  if (guideOptions.selectedIndex < 0) return;
  guideName.value = guideOptions.value;
  guideName.focus();
  guideOptions.hidden = true;
}

guideName.addEventListener('input', suggestGuides);
guideName.addEventListener('focus', suggestGuides);
guideName.addEventListener('keydown', (event) => {
  if (event.key === 'ArrowDown' && !guideOptions.hidden) {
    event.preventDefault();
    guideOptions.selectedIndex = 0;
    guideOptions.focus();
  } else if (event.key === 'Escape') {
    guideOptions.hidden = true;
  }
});
guideOptions.addEventListener('click', selectGuide);
guideOptions.addEventListener('keydown', (event) => {
  if (event.key === 'Enter') {
    event.preventDefault();
    selectGuide();
  } else if (event.key === 'Escape') {
    guideName.focus();
    guideOptions.hidden = true;
  }
});
guideName.closest('.guide-picker').addEventListener('focusout', (event) => {
  if (!event.currentTarget.contains(event.relatedTarget)) guideOptions.hidden = true;
});
