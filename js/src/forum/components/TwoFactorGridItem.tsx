import Component, { ComponentAttrs } from 'flarum/common/Component';
import Icon from 'flarum/common/components/Icon';
import type Mithril from 'mithril';

export interface TwoFactorGridItemAttrs extends ComponentAttrs {
  icon: string;
  title: string;
  value: Mithril.Children;
  action?: Mithril.Children;
  helpText?: string;
}

export default class TwoFactorGridItem extends Component<TwoFactorGridItemAttrs> {
  view() {
    const { icon: iconName, title, value, action, helpText } = this.attrs;

    return (
      <li className="TwoFactorGrid-item">
        <span className="TwoFactorGrid-icon">
          <Icon name={iconName} />
        </span>
        <div className="TwoFactorGrid-content">
          <span className="TwoFactorGrid-title">{title}</span>
          <span className="TwoFactorGrid-value">{value}</span>
          {helpText && <span className="helpText TwoFactorGrid-helpText">{helpText}</span>}
        </div>
        {action && <span className="TwoFactorGrid-actions">{action}</span>}
      </li>
    );
  }
}
