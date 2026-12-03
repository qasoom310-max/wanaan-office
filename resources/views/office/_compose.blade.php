            <form class="compose" data-compose>
                <div class="send-err" data-error role="alert" hidden></div>
                <div class="attached" data-attached></div>
                <div class="compose-row">
                    <label class="icon-btn" title="Attach files (pictures, PDF, Excel, CSV, text · up to 5, 10 MB each)">
                        <svg viewBox="0 0 20 20" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true"><path d="M14.5 9.5l-5.6 5.6a3.5 3.5 0 01-5-5l6.4-6.4a2.3 2.3 0 013.3 3.3l-6.3 6.3a1.2 1.2 0 01-1.7-1.7l5.6-5.6"/></svg>
                        <span class="sr-only">Attach files</span>
                        <input type="file" multiple hidden data-files accept=".jpg,.jpeg,.png,.gif,.webp,.pdf,.csv,.txt,.xlsx,.xls">
                    </label>
                    <textarea class="compose-text" rows="1" maxlength="8000" data-text placeholder="{{ $placeholder }}"></textarea>
                    <button class="send-btn" type="submit" title="Send (Enter)" aria-label="Send">
                        <svg viewBox="0 0 20 20" width="20" height="20" fill="currentColor" aria-hidden="true"><path d="M3.1 2.6a.75.75 0 01.8-.1l13.5 6.8a.75.75 0 010 1.4L3.9 17.5a.75.75 0 01-1-.9L4.7 10 2.9 3.4a.75.75 0 01.2-.8zM6 10.75l-1.2 4.4L14.6 10 4.8 4.85 6 9.25h5a.75.75 0 010 1.5H6z"/></svg>
                    </button>
                </div>
                <div class="compose-hint">Enter to send · Shift+Enter for a new line</div>
            </form>
