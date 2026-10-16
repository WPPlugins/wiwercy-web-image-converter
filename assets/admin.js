(function () {
            const slider = document.querySelector('#wwic-dashboard-quality, #wwic-quality');
            const number = document.querySelector('#wwic-dashboard-quality-number, #wwic-quality-number');
            if (!slider || !number) return;

            const clamp = value => Math.max(10, Math.min(100, Number(value || 10)));
            slider.addEventListener('input', () => { number.value = String(clamp(slider.value)); });
            number.addEventListener('input', () => {
                if (number.value === '') return;
                slider.value = String(clamp(number.value));
            });
            number.addEventListener('change', () => {
                number.value = String(clamp(number.value));
                slider.value = number.value;
            });
        }());
