const studioVariables = {
    label(field) {
        return field.label || field.key.replaceAll('_', ' ');
    },
    formFields(container, definitions) {
        container.replaceChildren(...definitions.map(field => {
            const group = document.createElement('div');
            const label = document.createElement('label');
            label.textContent = this.label(field);
            let control;
            if (field.type === 'boolean') {
                control = document.createElement('select');
                control.append(new Option('Choose', ''), new Option('Yes', 'true'), new Option('No', 'false'));
            } else {
                control = document.createElement('input');
                control.type = field.type === 'text' ? 'text' : 'number';
                control.maxLength = 2000;
                if (control.type === 'number') { control.step = field.type === 'integer' ? '1' : 'any'; }
            }
            control.required = true;
            control.name = field.key;
            control.id = container.id + '-field-' + field.key;
            label.htmlFor = control.id;
            group.append(label, control);
            return group;
        }));
    },
    values(container, definitions) {
        return Object.fromEntries(definitions.map(field => {
            const value = container.querySelector('[name="' + field.key + '"]').value;
            return [field.key, field.type === 'text' ? value : field.type === 'boolean' ? value === 'true' : Number(value)];
        }));
    },
};
